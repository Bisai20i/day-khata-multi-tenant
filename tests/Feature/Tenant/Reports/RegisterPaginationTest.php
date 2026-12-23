<?php

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseReportController;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Branches\BranchFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

test('a register sends one page of bills while its totals cover them all', function () {
    $domain = 'register-pages.tenant-test';
    $tenant = Tenant::create(['company_name' => 'Acme Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $payloads = $tenant->run(function () {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);
        $customer = Customer::factory()->create();
        $supplier = Supplier::factory()->create();

        // Rates whose VAT does not come out even, so a rounding slip would show.
        foreach (range(1, 27) as $number) {
            $lines = [['item_id' => $item->id, 'quantity' => 1, 'rate' => "{$number}.37"]];
            $sale = Sale::post(['customer_id' => $customer->id, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'cash'], $lines, $owner);
            Purchase::post(['supplier_id' => $supplier->id, 'bill_number' => "B{$number}", 'date' => '2026-06-01', 'payment_mode' => 'cash'], $lines, $owner);
        }

        // Listed, but not part of any total.
        $sale->forceFill(['status' => 'cancelled'])->saveQuietly();
        $reports = app(SalesPurchaseReportController::class);
        $range = ['2026-06-01', '2026-06-30', null, null, null, '', BranchFilter::inactive()];

        return ['sales' => $reports->salesRegisterPayload(...$range), 'purchases' => $reports->purchaseRegisterPayload(...$range)];
    });

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    foreach (['sales' => 'sales-register', 'purchases' => 'purchase-register'] as $rows => $register) {
        $url = "http://{$domain}/reports/{$register}?from=2026-06-01&to=2026-06-30";
        $expected = $payloads[$rows];
        expect($expected['rows'])->toHaveCount(27);

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->has($rows, 25)
            ->where("{$rows}.0.id", $expected['rows'][0]['id'])
            ->where('totals', $expected['totals'])
            ->where('pagination.total', 27)
            ->where('pagination.last_page', 2)
            ->where('pagination.next_page_url', fn (string $next) => str_contains($next, 'from=2026-06-01') && str_contains($next, 'page=2')));

        // Past the end shows the last page; the totals do not move.
        $this->get("{$url}&page=9")->assertOk()->assertInertia(fn ($page) => $page
            ->has($rows, 2)
            ->where("{$rows}.1.id", $expected['rows'][26]['id'])
            ->where('pagination.current_page', 2)
            ->where('totals', $expected['totals']));

        $this->get("{$url}&per_page=50")->assertInertia(fn ($page) => $page->has($rows, 27)->where('pagination.per_page', 50));
        $this->get("{$url}&per_page=100000")->assertInertia(fn ($page) => $page->where('pagination.per_page', 25));
    }

    $tenant->delete();
});
