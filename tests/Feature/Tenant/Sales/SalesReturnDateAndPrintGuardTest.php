<?php

use App\Enums\FiscalYearStatus;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Tenant;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * HTTP guards on the credit-note form and print (audit fixes): the return
 * date must be a Y-m-d date no later than today in Nepal, an IRD-mode note
 * cannot be back-dated behind the latest one, printing a pending/rejected
 * request never burns the credit note's "Original", and a failed render
 * rolls the print-log row back.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-05 06:00:00');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * @return array{0: Tenant, 1: int, 2: int}
 */
function salesReturnGuardFixture(string $domain, bool $irdMode = false): array
{
    $tenant = Tenant::create(['company_name' => 'Return Guard Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $saleId = null;
    $lineId = null;

    $tenant->run(function () use ($irdMode, &$saleId, &$lineId) {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        User::factory()->create(['email' => 'approver@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        CompanySetting::current()->update(['ird_mode_enabled' => $irdMode]);

        $item = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false]);
        $sale = Sale::post(
            ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'credit'],
            [['item_id' => $item->id, 'quantity' => 5, 'rate' => '10.00', 'discount' => 0]],
            $owner,
        );

        $saleId = $sale->id;
        $lineId = $sale->lines()->firstOrFail()->id;
    });

    test()->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    return [$tenant, $saleId, $lineId];
}

test('a credit note dated after today in Nepal is refused on the form', function () {
    $domain = 'return-guard-future.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain);

    $this->post("http://{$domain}/sales-returns", [
        'sale_id' => $saleId,
        'date' => '2026-06-06',
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasErrors(['date' => 'The return date cannot be in the future.']);

    $this->post("http://{$domain}/sales-returns/request", [
        'sale_id' => $saleId,
        'date' => '2026-06-06',
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasErrors('date');

    $tenant->run(fn () => expect(SalesReturn::query()->count())->toBe(0));
});

test('a credit note date must be a zero-padded Y-m-d date', function (string $date) {
    $domain = 'return-guard-format-'.md5($date).'.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain);

    $this->post("http://{$domain}/sales-returns", [
        'sale_id' => $saleId,
        'date' => $date,
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasErrors('date');

    $tenant->run(fn () => expect(SalesReturn::query()->count())->toBe(0));
})->with(['2026-6-5', '06/05/2026', '2026-06-05 10:00:00']);

test('a credit note dated today in Nepal posts', function () {
    $domain = 'return-guard-today.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain);

    $this->post("http://{$domain}/sales-returns", [
        'sale_id' => $saleId,
        'date' => now('Asia/Kathmandu')->toDateString(),
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasNoErrors();

    $tenant->run(fn () => expect(SalesReturn::query()->where('status', 'posted')->count())->toBe(1));
});

test('with IRD mode on the form refuses a credit note dated before the latest one', function () {
    $domain = 'return-guard-ird-order.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain, irdMode: true);

    $this->post("http://{$domain}/sales-returns", [
        'sale_id' => $saleId,
        'date' => '2026-06-04',
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasNoErrors();

    $this->post("http://{$domain}/sales-returns", [
        'sale_id' => $saleId,
        'date' => '2026-06-03',
        'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]],
    ])->assertSessionHasErrors(['lines' => 'Under IRD e-billing rules credit notes must be issued in date order: the latest credit note in this fiscal year is dated 2026-06-04, so this one cannot be dated earlier.']);

    $tenant->run(fn () => expect(SalesReturn::query()->count())->toBe(1));
});

test('printing a pending or rejected request logs nothing, so the approved note still prints as the original', function () {
    $domain = 'return-guard-request-print.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain);

    $pendingId = null;
    $rejectedId = null;
    $tenant->run(function () use ($saleId, $lineId, &$pendingId, &$rejectedId) {
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();

        $pendingId = SalesReturn::request(['sale_id' => $saleId, 'date' => '2026-06-02', 'reason' => null], [['sale_line_id' => $lineId, 'quantity' => '1']], $owner)->id;
        $rejected = SalesReturn::request(['sale_id' => $saleId, 'date' => '2026-06-02', 'reason' => null], [['sale_line_id' => $lineId, 'quantity' => '1']], $owner);
        $rejected->reject('Customer kept the goods');
        $rejectedId = $rejected->id;
    });

    $this->get("http://{$domain}/sales-returns/{$pendingId}/print")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("http://{$domain}/sales-returns/{$rejectedId}/print")->assertOk();

    $tenant->run(function () use ($pendingId, $rejectedId) {
        expect(PrintLog::query()->count())->toBe(0);

        SalesReturn::findOrFail($pendingId)->approve(User::query()->where('email', 'approver@example.com')->firstOrFail());

        expect(PrintLog::copiesPrinted(SalesReturn::findOrFail($rejectedId)))->toBe(0);
    });

    $this->get("http://{$domain}/sales-returns/{$pendingId}/print")->assertOk();

    $tenant->run(fn () => expect(PrintLog::query()
        ->where('printable_id', $pendingId)
        ->where('printable_type', (new SalesReturn)->getMorphClass())
        ->pluck('copy_number')
        ->all())->toBe([1]));
});

test('a credit note print that fails to render rolls its print-log row back', function () {
    $domain = 'return-guard-print-rollback.tenant-test';
    [$tenant, $saleId, $lineId] = salesReturnGuardFixture($domain);

    $returnId = null;
    $tenant->run(function () use ($saleId, $lineId, &$returnId) {
        $returnId = SalesReturn::post(
            ['sale_id' => $saleId, 'date' => '2026-06-02', 'reason' => null],
            [['sale_line_id' => $lineId, 'quantity' => '1']],
            User::query()->where('email', 'owner@example.com')->firstOrFail(),
        )->id;
    });

    Pdf::shouldReceive('loadView')->once()->andThrow(new RuntimeException('dompdf exploded'));

    $this->get("http://{$domain}/sales-returns/{$returnId}/print")->assertServerError();

    $tenant->run(fn () => expect(PrintLog::query()->count())->toBe(0));
});
