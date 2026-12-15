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
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * IRD print lock (ird.md 16.9 D1-D3, 16.12 T-A2/T-A9/T-B3): with IRD mode
 * off a printed bill is still amended and cancelled exactly as before; with
 * it on, the first print locks the bill against amend() and a direct
 * cancel(), and a cancel reason needs 10+ characters.
 *
 * Every test is pinned to 2026-06-05 so amend()'s "current BS month" rule
 * holds for a bill dated that day.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-05 10:00:00');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function irdLockTenant(string $domain, bool $irdMode): Tenant
{
    $tenant = Tenant::create(['company_name' => 'IRD Lock Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () use ($irdMode) {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
        CompanySetting::current()->update(['ird_mode_enabled' => $irdMode]);
    });

    return $tenant;
}

function irdLockOwner(): User
{
    return User::query()->where('email', 'owner@example.com')->firstOrFail();
}

/**
 * A 1000.00 + 13% VAT full invoice (total 1130.00). Call inside $tenant->run().
 */
function irdLockSale(string $paymentMode = 'credit'): Sale
{
    $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

    return Sale::post(
        ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => '2026-06-05', 'payment_mode' => $paymentMode],
        [['item_id' => $item->id, 'quantity' => 1, 'rate' => '1000.00', 'discount' => 0]],
        irdLockOwner(),
    );
}

/**
 * Amend payload: same buyer and item, new rate.
 *
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function irdLockAmendPayload(Sale $sale, string $rate): array
{
    return [
        ['customer_id' => $sale->customer_id, 'invoice_type' => 'full', 'date' => '2026-06-05', 'payment_mode' => 'credit'],
        [['item_id' => $sale->lines()->value('item_id'), 'quantity' => 1, 'rate' => $rate, 'discount' => 0]],
    ];
}

test('with IRD mode off a printed bill is not locked and can still be amended under the same number', function () {
    $tenant = irdLockTenant('ird-lock-off-amend.tenant-test', irdMode: false);

    $tenant->run(function () {
        $sale = irdLockSale();
        PrintLog::record($sale, irdLockOwner());
        $invoiceNumber = $sale->invoice_number;

        expect($sale->isFinalized())->toBeTrue()
            ->and($sale->isIrdLocked())->toBeFalse()
            ->and(implode(' ', $sale->editBlockers()))->not->toContain('IRD e-billing');

        [$data, $lines] = irdLockAmendPayload($sale, '1200.00');
        $amended = $sale->amend($data, $lines, irdLockOwner());

        expect($amended->invoice_number)->toBe($invoiceNumber)
            ->and($amended->taxable_amount)->toBe('1200.00')
            ->and($amended->vat_amount)->toBe('156.00')
            ->and($amended->total)->toBe('1356.00')
            ->and((int) $amended->edit_count)->toBe(1);
    });
});

test('with IRD mode off a printed bill can still be cancelled directly, even with a short reason', function () {
    $tenant = irdLockTenant('ird-lock-off-cancel.tenant-test', irdMode: false);

    $tenant->run(function () {
        $sale = irdLockSale();
        PrintLog::record($sale, irdLockOwner());

        $sale->cancel(irdLockOwner(), 'oops');

        expect($sale->fresh()->status)->toBe('cancelled')
            ->and($sale->fresh()->cancel_reason)->toBe('oops')
            ->and(SalesReturn::query()->count())->toBe(0);
    });
});

test('with IRD mode on an unprinted bill is not locked and can still be amended', function () {
    $tenant = irdLockTenant('ird-lock-on-unprinted.tenant-test', irdMode: true);

    $tenant->run(function () {
        $sale = irdLockSale();

        expect($sale->isFinalized())->toBeFalse()
            ->and($sale->isIrdLocked())->toBeFalse()
            ->and($sale->editBlockers())->toBe([]);

        [$data, $lines] = irdLockAmendPayload($sale, '900.00');
        $amended = $sale->amend($data, $lines, irdLockOwner());

        expect($amended->total)->toBe('1017.00');
    });
});

test('with IRD mode on the first print locks the bill against amend', function () {
    $tenant = irdLockTenant('ird-lock-on-amend.tenant-test', irdMode: true);

    $tenant->run(function () {
        $sale = irdLockSale();
        PrintLog::record($sale, irdLockOwner());

        expect($sale->isIrdLocked())->toBeTrue()
            ->and(implode(' ', $sale->editBlockers()))->toContain('printed and issued under IRD e-billing rules');

        [$data, $lines] = irdLockAmendPayload($sale, '1200.00');

        expect(fn () => $sale->amend($data, $lines, irdLockOwner()))
            ->toThrow(InvalidArgumentException::class, 'printed and issued under IRD e-billing rules');

        $fresh = $sale->fresh();

        expect($fresh->total)->toBe('1130.00')
            ->and((int) $fresh->edit_count)->toBe(0)
            ->and($fresh->edited_at)->toBeNull();
    });
});

test('with IRD mode on a printed bill cannot be cancelled directly', function () {
    $tenant = irdLockTenant('ird-lock-on-cancel.tenant-test', irdMode: true);

    $tenant->run(function () {
        $sale = irdLockSale();
        PrintLog::record($sale, irdLockOwner());

        expect(fn () => $sale->cancel(irdLockOwner(), 'Customer returned the goods'))
            ->toThrow(InvalidArgumentException::class, 'Cancel it by issuing a credit note.');

        expect($sale->fresh()->status)->toBe('posted')
            ->and($sale->fresh()->reversal_journal_voucher_id)->toBeNull();
    });
});

test('with IRD mode on an unprinted bill is cancelled directly only with a reason of at least 10 characters', function () {
    $tenant = irdLockTenant('ird-lock-on-reason.tenant-test', irdMode: true);

    $tenant->run(function () {
        $sale = irdLockSale();

        expect(fn () => $sale->cancel(irdLockOwner(), '  too short  '))
            ->toThrow(InvalidArgumentException::class, 'at least 10 characters');

        expect($sale->fresh()->status)->toBe('posted');

        $sale->cancel(irdLockOwner(), 'Wrong customer selected');

        expect($sale->fresh()->status)->toBe('cancelled')
            ->and($sale->fresh()->cancel_reason)->toBe('Wrong customer selected');
    });
});

test('printing through the sale print route writes the print log that locks the bill', function () {
    $domain = 'ird-lock-print-route.tenant-test';
    $tenant = irdLockTenant($domain, irdMode: true);

    $saleId = $tenant->run(fn () => irdLockSale()->id);

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);
    $this->get("http://{$domain}/sales/{$saleId}/print")->assertOk();

    $tenant->run(function () use ($saleId) {
        $sale = Sale::query()->findOrFail($saleId);

        expect(PrintLog::copiesPrinted($sale))->toBe(1)
            ->and($sale->isIrdLocked())->toBeTrue();
    });
});

test('the cancel route turns a printed IRD bill into a cancellation credit note and keeps the bill posted', function () {
    $domain = 'ird-lock-cancel-route.tenant-test';
    $tenant = irdLockTenant($domain, irdMode: true);

    $saleId = $tenant->run(function () {
        $sale = irdLockSale();
        PrintLog::record($sale, irdLockOwner());

        return $sale->id;
    });

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $this->post("http://{$domain}/sales/{$saleId}/cancel", ['reason' => 'too short'])
        ->assertSessionHasErrors('reason');

    expect($tenant->run(fn () => SalesReturn::query()->count()))->toBe(0);

    $this->post("http://{$domain}/sales/{$saleId}/cancel", ['reason' => 'Buyer refused the delivery'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $tenant->run(function () use ($saleId) {
        $sale = Sale::query()->findOrFail($saleId);
        $creditNote = SalesReturn::query()->sole();

        expect($sale->status)->toBe('posted')
            ->and($sale->cancelled_at)->toBeNull()
            ->and($creditNote->sale_id)->toBe($saleId)
            ->and($creditNote->credit_note_kind)->toBe('cancellation')
            ->and($creditNote->status)->toBe('posted')
            ->and($creditNote->total)->toBe('1130.00');
    });
});
