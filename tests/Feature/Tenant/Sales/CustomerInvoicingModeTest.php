<?php

use App\Enums\FiscalYearStatus;
use App\Enums\VoucherType;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

function provisionInvoicingModeTenant(string $domain): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Invoicing Mode Co']);
    $tenant->domains()->create(['domain' => $domain]);

    return $tenant;
}

function invoicingModeAdmin(string $email = 'owner@example.com'): User
{
    return User::factory()->create([
        'email' => $email,
        'role_id' => Role::where('slug', 'admin')->value('id'),
    ]);
}

function invoicingModeOpenYear(): FiscalYear
{
    return FiscalYear::create([
        'name' => 'FY1',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => FiscalYearStatus::Open,
    ]);
}

function loginInvoicingModeUser(string $domain, string $email = 'owner@example.com'): void
{
    test()->post("http://{$domain}/login", ['email' => $email, 'password' => 'password']);
}

test('customer invoicing_mode can be set to valid modes or null on store and update, and invalid values are rejected', function () {
    $domain = 'customer-invoicing-mode-crud.tenant-test';
    $tenant = provisionInvoicingModeTenant($domain);

    $tenant->run(function () {
        invoicingModeAdmin();
    });

    loginInvoicingModeUser($domain);

    foreach (['full', 'abbreviated', 'both', null] as $index => $mode) {
        $name = 'Customer '.($mode ?? 'default')." {$index}";

        $this->post("http://{$domain}/customers", [
            'name' => $name,
            'invoicing_mode' => $mode,
        ])->assertRedirect("http://{$domain}/customers");

        $tenant->run(function () use ($name, $mode) {
            $customer = Customer::where('name', $name)->firstOrFail();
            expect($customer->invoicing_mode)->toBe($mode);
        });
    }

    $this->post("http://{$domain}/customers", [
        'name' => 'Invalid Mode Customer',
        'invoicing_mode' => 'pan',
    ])->assertSessionHasErrors('invoicing_mode');

    $customerId = null;
    $tenant->run(function () use (&$customerId) {
        $customerId = Customer::factory()->create(['invoicing_mode' => null])->id;
    });

    foreach (['full', 'abbreviated', 'both', null] as $mode) {
        $this->put("http://{$domain}/customers/{$customerId}", [
            'name' => 'Updated Customer',
            'invoicing_mode' => $mode,
        ])->assertRedirect("http://{$domain}/customers");

        $tenant->run(function () use ($customerId, $mode) {
            expect(Customer::findOrFail($customerId)->invoicing_mode)->toBe($mode);
        });
    }

    $this->put("http://{$domain}/customers/{$customerId}", [
        'name' => 'Updated Customer',
        'invoicing_mode' => 'invalid-mode',
    ])->assertSessionHasErrors('invoicing_mode');

    $tenant->delete();
});

test('a customer with invoicing_mode both can receive full and abbreviated sales within ceiling, and rejects above ceiling or pan', function () {
    $domain = 'customer-invoicing-mode-both.tenant-test';
    $tenant = provisionInvoicingModeTenant($domain);

    $customerId = null;
    $itemId = null;

    $tenant->run(function () use (&$customerId, &$itemId) {
        invoicingModeOpenYear();
        invoicingModeAdmin();
        $customerId = Customer::factory()->create(['invoicing_mode' => 'both'])->id;
        $itemId = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false])->id;
    });

    loginInvoicingModeUser($domain);

    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'invoice_type' => 'full',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '500.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '500']],
    ])->assertRedirect("http://{$domain}/sales");

    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'invoice_type' => 'abbreviated',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '10000.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '10000']],
    ])->assertRedirect("http://{$domain}/sales");

    $tenant->run(function () {
        $fullSale = Sale::where('invoice_type', 'full')->firstOrFail();
        $abitSale = Sale::where('invoice_type', 'abbreviated')->firstOrFail();

        expect($fullSale->journalVoucher->voucher_type)->toBe(VoucherType::Sale)
            ->and($abitSale->journalVoucher->voucher_type)->toBe(VoucherType::SaleAbbreviated);
    });

    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'invoice_type' => 'abbreviated',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '10001.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '10001']],
    ])->assertSessionHasErrors('lines');

    $this->post("http://{$domain}/sales", [
        'customer_id' => $customerId,
        'invoice_type' => 'pan',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '500.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '500']],
    ])->assertSessionHasErrors('lines');

    $tenant->delete();
});

test('single-mode customers reject mismatched invoice_type on sale creation', function () {
    $domain = 'customer-invoicing-mode-single.tenant-test';
    $tenant = provisionInvoicingModeTenant($domain);

    $fullCustomerId = null;
    $abitCustomerId = null;
    $itemId = null;

    $tenant->run(function () use (&$fullCustomerId, &$abitCustomerId, &$itemId) {
        invoicingModeOpenYear();
        invoicingModeAdmin();
        $fullCustomerId = Customer::factory()->create(['invoicing_mode' => 'full'])->id;
        $abitCustomerId = Customer::factory()->create(['invoicing_mode' => 'abbreviated'])->id;
        $itemId = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false])->id;
    });

    loginInvoicingModeUser($domain);

    $this->post("http://{$domain}/sales", [
        'customer_id' => $fullCustomerId,
        'invoice_type' => 'abbreviated',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '250.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '250']],
    ])->assertSessionHasErrors('lines');

    $this->post("http://{$domain}/sales", [
        'customer_id' => $abitCustomerId,
        'invoice_type' => 'full',
        'date' => '2026-06-01',
        'payment_mode' => 'credit',
        'expected_total' => '250.00',
        'lines' => [['item_id' => $itemId, 'quantity' => '1', 'rate' => '250']],
    ])->assertSessionHasErrors('lines');

    $tenant->run(function () {
        expect(Sale::count())->toBe(0);
    });

    $tenant->delete();
});

test('sales index and abbreviated sales index separate full and abbreviated invoices and totals, and abbreviated export returns 200', function () {
    $domain = 'customer-invoicing-mode-lists.tenant-test';
    $tenant = provisionInvoicingModeTenant($domain);

    $fullSaleId = null;
    $abitSaleId = null;

    $tenant->run(function () use (&$fullSaleId, &$abitSaleId) {
        invoicingModeOpenYear();
        $admin = invoicingModeAdmin();
        $customer = Customer::factory()->create(['invoicing_mode' => 'both']);
        $item = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false]);

        $fullSaleId = Sale::post(
            ['customer_id' => $customer->id, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'credit'],
            [['item_id' => $item->id, 'quantity' => '1', 'rate' => '1500']],
            $admin,
        )->id;

        $abitSaleId = Sale::post(
            ['customer_id' => $customer->id, 'invoice_type' => 'abbreviated', 'date' => '2026-06-01', 'payment_mode' => 'credit'],
            [['item_id' => $item->id, 'quantity' => '1', 'rate' => '350']],
            $admin,
        )->id;
    });

    loginInvoicingModeUser($domain);

    $this->get("http://{$domain}/sales")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Sales/Index')
            ->where('abbreviatedOnly', false)
            ->has('sales.data', 1)
            ->where('sales.data.0.id', $fullSaleId)
            ->where('totals.total', '1500.00')
        );

    $this->get("http://{$domain}/sales/abbreviated")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Sales/Index')
            ->where('abbreviatedOnly', true)
            ->has('sales.data', 1)
            ->where('sales.data.0.id', $abitSaleId)
            ->where('totals.total', '350.00')
        );

    $this->get("http://{$domain}/sales/abbreviated/export")->assertOk();

    $this->get("http://{$domain}/sales/{$abitSaleId}")
        ->assertRedirectContains('/sales/abbreviated');

    $tenant->delete();
});

test('null invoicing_mode falls back to company default including pan mode and cancelled abbreviated sales appear on cancelled list', function () {
    $domain = 'customer-invoicing-mode-fallback.tenant-test';
    $tenant = provisionInvoicingModeTenant($domain);
    $customer = null;
    $item = null;
    $cancelledAbitId = null;

    $tenant->run(function () use (&$customer, &$item, &$cancelledAbitId) {
        $admin = invoicingModeAdmin();
        invoicingModeOpenYear();

        $customer = Customer::factory()->create(['invoicing_mode' => null]);
        $item = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false]);

        $cancelledSale = Sale::post(
            ['customer_id' => $customer->id, 'invoice_type' => 'abbreviated', 'date' => '2026-06-01', 'payment_mode' => 'credit'],
            [['item_id' => $item->id, 'quantity' => '1', 'rate' => '100']],
            $admin,
        );
        $cancelledSale->cancel($admin, 'Test cancellation');
        $cancelledAbitId = $cancelledSale->id;

        CompanySetting::current()->update(['active_invoice_type' => 'pan']);

        $panSale = Sale::post(
            ['customer_id' => $customer->id, 'invoice_type' => '', 'date' => '2026-06-01', 'payment_mode' => 'credit'],
            [['item_id' => $item->id, 'quantity' => '1', 'rate' => '100']],
            $admin,
        );
        expect($panSale->invoice_type)->toBe('pan');
    });

    loginInvoicingModeUser($domain);

    $this->get("http://{$domain}/sales/cancelled")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Sales/Cancelled')
            ->has('sales.data', 1)
            ->where('sales.data.0.id', $cancelledAbitId)
        );

    $tenant->delete();
});
