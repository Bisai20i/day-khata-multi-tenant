<?php

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseReportController;
use App\Http\Controllers\Tenant\Reports\TaxBookDownloadController;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Reports\TaxBookFormat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

function taxBookTestTenant(string $domain): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Acme & Sons']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        $admin = User::factory()->create(['email' => 'owner@example.com', 'role_id' => Role::where('slug', 'admin')->value('id')]);
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

        Sale::post(
            ['customer_id' => Customer::factory()->create(['name' => 'Buyer <One>'])->id, 'invoice_type' => 'full', 'date' => '2026-06-01', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => 1000, 'discount' => 0]],
            $admin,
        );
        Purchase::post(
            ['supplier_id' => Supplier::factory()->create()->id, 'date' => '2026-06-01', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => 200, 'discount' => 0]],
            $admin,
        );
    });

    test()->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    return $tenant;
}

test('every book streams a PDF for the requested period', function (string $book) {
    $domain = "tax-book-pdf-{$book}.tenant-test";
    $tenant = taxBookTestTenant($domain);

    $response = $this->get("http://{$domain}/reports/{$book}/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain("{$book}-2026-06-01-to-2026-06-30.pdf");

    $tenant->delete();
})->with(TaxBookFormat::slugs());

test('the sales book XML carries escaped buyer text, exact money and totals', function () {
    $domain = 'tax-book-xml-sales.tenant-test';
    $tenant = taxBookTestTenant($domain);

    $response = $this->get("http://{$domain}/reports/sales-vat-book/xml?from=2026-06-01&to=2026-06-30")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/xml');

    $xml = simplexml_load_string($response->getContent());

    expect($xml->getName())->toBe('SalesBook')
        ->and((string) $xml->Header->CompanyName)->toBe('Acme & Sons')
        ->and((string) $xml->Header->From)->toBe('2026-06-01')
        ->and(count($xml->Rows->Invoice))->toBe(1)
        ->and((string) $xml->Rows->Invoice[0]->Buyer_Name)->toBe('Buyer <One>')
        ->and((string) $xml->Rows->Invoice[0]->Taxable_Amount)->toBe('1000.00')
        ->and((string) $xml->Rows->Invoice[0]->VAT_Amount)->toBe('130.00')
        ->and((string) $xml->Totals->Count)->toBe('1')
        ->and((string) $xml->Totals->Taxable_Amount)->toBe('1000.00');

    $tenant->delete();
});

test('the purchase book XML lists the purchase and the return registers are empty but well-formed', function () {
    $domain = 'tax-book-xml-purchase.tenant-test';
    $tenant = taxBookTestTenant($domain);

    $purchase = simplexml_load_string($this->get("http://{$domain}/reports/purchase-vat-book/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());
    $returns = simplexml_load_string($this->get("http://{$domain}/reports/sales-return-register/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());

    expect(count($purchase->Rows->Bill))->toBe(1)
        ->and((string) $purchase->Rows->Bill[0]->Taxable_Amount)->toBe('200.00')
        ->and(count($returns->Rows->CreditNote))->toBe(0)
        ->and((string) $returns->Totals->TDS_Amount)->toBe('0.00');

    $tenant->delete();
});

test('a reversed or half-supplied range is rejected, as on the on-screen books', function () {
    $domain = 'tax-book-range.tenant-test';
    $tenant = taxBookTestTenant($domain);

    $this->get("http://{$domain}/reports/sales-vat-book/pdf?from=2026-06-30&to=2026-06-01")->assertSessionHasErrors('to');
    $this->get("http://{$domain}/reports/sales-vat-book/xml?from=2026-06-01")->assertSessionHasErrors('to');

    $tenant->delete();
});

test('the tax book PDF lists at most PDF_ROW_CAP rows but totals and counts the whole book', function () {
    $domain = 'tax-book-pdf-cap.tenant-test';
    $tenant = taxBookTestTenant($domain);

    $tenant->run(function () {
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

        Sale::post(
            ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => '2026-06-02', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => 500, 'discount' => 0]],
            $admin,
        );
    });

    // Same controller, cap of one row, so two invoices are enough to cross it.
    app()->bind(TaxBookDownloadController::class, fn ($app) => new class($app->make(SalesPurchaseReportController::class)) extends TaxBookDownloadController
    {
        public const PDF_ROW_CAP = 1;
    });

    $captured = new ArrayObject;

    Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $view, array $data) use ($captured) {
        $captured['view'] = $view;
        $captured['data'] = $data;

        $fake = Mockery::mock();
        $fake->shouldReceive('stream')->andReturn(response('%PDF-fake', 200, ['Content-Type' => 'application/pdf']));

        return $fake;
    });

    $this->get("http://{$domain}/reports/sales-vat-book/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    $data = $captured['data'];

    expect($captured['view'])->toBe('pdf.tax-book')
        ->and($data['rows'])->toHaveCount(1)
        ->and($data['count'])->toBe(2)
        // Both invoices are totalled even though only the first is listed.
        ->and($data['totals']['taxable_amount'])->toBe('1500.00')
        ->and($data['totals']['vat_amount'])->toBe('195.00');

    $html = $tenant->run(fn () => view($captured['view'], $data)->render());

    expect($html)->toContain('Showing the first 1 of 2 rows - use the XML or Excel download for the full list.')
        ->and($html)->toContain('Total (2 rows)');

    $tenant->delete();
});
