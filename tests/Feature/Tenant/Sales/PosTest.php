<?php

use App\Enums\FiscalYearStatus;
use App\Enums\StockMovementType;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\JournalVoucher;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

function provisionPosTestTenant(string $domain): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Acme Co']);
    $tenant->domains()->create(['domain' => $domain]);

    return $tenant;
}

function loginPosTestUser(string $domain): void
{
    test()->post("http://{$domain}/login", [
        'email' => 'owner@example.com',
        'password' => 'password',
    ]);
}

test('the pos page renders its expected Inertia component with items and customers', function () {
    $domain = 'pos-page-render.tenant-test';
    $tenant = provisionPosTestTenant($domain);

    $tenant->run(function () {
        User::factory()->create(['email' => 'owner@example.com']);
        Item::factory()->create(['name' => 'Instant Noodles', 'is_vatable' => true, 'is_stockable' => true]);
    });

    loginPosTestUser($domain);

    // The tenant migrations seed the walk-in customer, so a fresh tenant
    // already has exactly one.
    $this->get("http://{$domain}/pos")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/Sales/Pos')
            ->has('customers', 1)
            ->where('customers.0.name', 'Walk-in customer')
            ->has('items', 1)
            ->has('categories')
            ->has('bankAccounts')
            ->has('tdsAccounts')
            ->has('stores')
            // An exact 4dp Quantity string, never a float: the cashier's screen
            // compares it against cart quantities through the shared money
            // module, which refuses floats outright (CONTRACTS C8/C10).
            ->where('items.0.current_stock', '0.0000')
        );

    $tenant->delete();
});

test('the pos page reports each stockable item\'s net on-hand quantity across all its movements', function () {
    $domain = 'pos-current-stock.tenant-test';
    $tenant = provisionPosTestTenant($domain);

    $tenant->run(function () {
        User::factory()->create(['email' => 'owner@example.com']);
        $store = Store::factory()->create();
        $stockable = Item::factory()->create(['name' => 'Stockable Item', 'is_stockable' => true]);
        Item::factory()->create(['name' => 'Service Item', 'is_stockable' => false]);

        $stockable->recordStockMovement(StockMovementType::Opening, 20, '2026-01-01', $store->id);
        $stockable->recordStockMovement(StockMovementType::Sale, 6, '2026-01-02', $store->id);
    });

    loginPosTestUser($domain);

    // Items are ordered by name: "Service Item" (non-stockable) sorts before
    // "Stockable Item" (opening 20 minus a sale of 6 = 14 on hand).
    $this->get("http://{$domain}/pos")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/Sales/Pos')
            ->where('items.0.name', 'Service Item')
            ->where('items.0.current_stock', null)
            ->where('items.1.name', 'Stockable Item')
            ->where('items.1.current_stock', '14.0000')
        );

    $tenant->delete();
});

test('a POS-shaped payload posts a sale through the existing sales store route', function () {
    $domain = 'pos-sale-store-http.tenant-test';
    $tenant = provisionPosTestTenant($domain);

    $customerId = null;
    $itemId = null;
    $tenant->run(function () use (&$customerId, &$itemId) {
        User::factory()->create(['email' => 'owner@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        // Sold without any prior stock - this test is only about the HTTP
        // payload shape, not stock policy, so opt out of the negative-stock
        // guard.
        CompanySetting::current()->update(['allow_negative_stock' => true]);
        $customerId = Customer::factory()->create()->id;
        $itemId = Item::factory()->create(['is_vatable' => true, 'is_stockable' => true])->id;
    });

    loginPosTestUser($domain);

    // Shape mirrors Pos.vue's completeSale() transform: numeric strings for
    // quantity/rate coerced to numbers, empty optional fields dropped/blank,
    // same as Sales/Create.vue already submits.
    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'store_id' => null,
        'invoice_type' => 'full',
        'date' => '2026-06-01',
        'payment_mode' => 'cash',
        'bank_account_id' => null,
        'discount' => 0,
        'vat_rate' => 13,
        'tds_account_id' => null,
        'tds_amount' => 0,
        'narration' => '',
        'lines' => [
            ['item_id' => $itemId, 'quantity' => 2, 'rate' => 50, 'discount' => 0],
        ],
    ])->assertRedirect("http://{$domain}/sales");

    $tenant->run(function () {
        expect(Sale::query()->count())->toBe(1);
        expect(Sale::query()->first()->total)->toBe('113.00');
    });

    $tenant->delete();
});

test('a POS quick-sale with partial cash/bank payment posts correctly', function () {
    $domain = 'pos-sale-partial-http.tenant-test';
    $tenant = provisionPosTestTenant($domain);

    $customerId = null;
    $itemId = null;
    $bankAccountId = null;
    $tenant->run(function () use (&$customerId, &$itemId, &$bankAccountId) {
        User::factory()->create(['email' => 'owner@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        $customerId = Customer::factory()->create()->id;
        $itemId = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false])->id;
        $bankAccountId = Account::factory()->create([
            'account_group_id' => AccountGroup::where('name', 'Current Assets')->firstOrFail()->id,
            'account_subgroup_id' => null,
            'code' => 'BANK-POS01',
            'name' => 'POS Settlement Bank',
        ])->id;
    });

    loginPosTestUser($domain);

    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'invoice_type' => 'full',
        'date' => '2026-06-01',
        'payment_mode' => 'partial',
        'bank_account_id' => $bankAccountId,
        'vat_rate' => 13,
        'cash_amount' => 60,
        'bank_amount' => 40,
        'lines' => [
            ['item_id' => $itemId, 'quantity' => 1, 'rate' => 100, 'discount' => 0],
        ],
    ])->assertRedirect("http://{$domain}/sales");

    $tenant->run(function () {
        expect(Sale::query()->count())->toBe(1);
        $sale = Sale::query()->first();
        expect($sale->payment_mode)->toBe('partial')
            ->and($sale->cash_amount)->toBe('60.00')
            ->and($sale->bank_amount)->toBe('40.00');
    });

    $tenant->delete();
});

test('a POS estimate renders the cart as a PDF without posting anything', function () {
    $domain = 'pos-estimate-http.tenant-test';
    $tenant = provisionPosTestTenant($domain);

    $customerId = null;
    $itemId = null;
    $tenant->run(function () use (&$customerId, &$itemId) {
        User::factory()->create(['email' => 'owner@example.com']);
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        $customerId = Customer::factory()->create()->id;
        // Stockable with nothing on the shelf: an estimate is a price, so the
        // stock guard that would stop this sale must not stop its estimate.
        $itemId = Item::factory()->create(['is_vatable' => true, 'is_stockable' => true])->id;
    });

    loginPosTestUser($domain);

    // Shape mirrors usePosCheckout's toSalePayload(), minus expected_total.
    $this->postJson("http://{$domain}/pos/estimate", [
        'customer_id' => $customerId,
        'store_id' => null,
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'bank_account_id' => null,
        'discount' => '0',
        'discount_type' => 'flat',
        'cash_amount' => '0',
        'bank_amount' => '0',
        'tds_account_id' => null,
        'tds_amount' => '0',
        'narration' => '',
        'lines' => [
            ['item_id' => $itemId, 'quantity' => '2', 'bonus_quantity' => '1', 'rate' => '50', 'discount' => '10', 'discount_type' => 'percentage'],
        ],
    ])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $tenant->run(function () {
        expect(Sale::query()->count())->toBe(0)
            ->and(JournalVoucher::query()->count())->toBe(0)
            ->and(PrintLog::query()->count())->toBe(0);
    });

    $tenant->delete();
});
