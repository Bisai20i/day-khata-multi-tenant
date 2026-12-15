<?php

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Tenant\Reports\RegisterDownloadController;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseReportController;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Reports\RegisterFormat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
});

function registerDownloadTenant(string $domain): Tenant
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

test('every register streams a PDF for the requested period', function (string $register) {
    $domain = "register-pdf-{$register}.tenant-test";
    $tenant = registerDownloadTenant($domain);

    $response = $this->get("http://{$domain}/reports/{$register}/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain("{$register}-2026-06-01-to-2026-06-30.pdf");

    $tenant->delete();
})->with(RegisterFormat::slugs());

test('the sales register XML carries escaped customer text, exact money and posted totals', function () {
    $domain = 'register-xml-sales.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $response = $this->get("http://{$domain}/reports/sales-register/xml?from=2026-06-01&to=2026-06-30")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/xml');

    $xml = simplexml_load_string($response->getContent());

    expect($xml->getName())->toBe('SalesRegister')
        ->and((string) $xml->Header->CompanyName)->toBe('Acme & Sons')
        ->and(count($xml->Rows->Invoice))->toBe(1)
        ->and((string) $xml->Rows->Invoice[0]->SN)->toBe('1')
        ->and((string) $xml->Rows->Invoice[0]->Customer_Name)->toBe('Buyer <One>')
        ->and((string) $xml->Rows->Invoice[0]->Taxable_Amount)->toBe('1000.00')
        ->and((string) $xml->Rows->Invoice[0]->VAT_Amount)->toBe('130.00')
        ->and((string) $xml->Totals->Count)->toBe('1')
        ->and((string) $xml->Totals->Taxable_Amount)->toBe('1000.00')
        ->and((string) $xml->Totals->VAT_Amount)->toBe('130.00');

    $tenant->delete();
});

test('the purchase register XML lists the purchase with its totals', function () {
    $domain = 'register-xml-purchase.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $xml = simplexml_load_string($this->get("http://{$domain}/reports/purchase-register/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());

    expect($xml->getName())->toBe('PurchaseRegister')
        ->and(count($xml->Rows->Bill))->toBe(1)
        ->and((string) $xml->Rows->Bill[0]->Taxable_Amount)->toBe('200.00')
        ->and((string) $xml->Totals->VAT_Amount)->toBe('26.00');

    $tenant->delete();
});

test('the unified VAT register XML totals output and input VAT separately with net payable', function () {
    $domain = 'register-xml-vat.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $xml = simplexml_load_string($this->get("http://{$domain}/reports/vat-register/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());

    expect($xml->getName())->toBe('UnifiedVatRegister')
        ->and(count($xml->Rows->Transaction))->toBe(2)
        ->and((string) $xml->Totals->Count)->toBe('2')
        ->and((string) $xml->OutputVat->VAT_Amount)->toBe('130.00')
        ->and((string) $xml->InputVat->VAT_Amount)->toBe('26.00')
        ->and((string) $xml->NetVatPayable->VAT_Amount)->toBe('104.00');

    $tenant->delete();
});

test('a reversed or half-supplied range is rejected, as on the on-screen registers', function () {
    $domain = 'register-range.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $this->get("http://{$domain}/reports/sales-register/pdf?from=2026-06-30&to=2026-06-01")->assertSessionHasErrors('to');
    $this->get("http://{$domain}/reports/vat-register/xml?from=2026-06-01")->assertSessionHasErrors('to');

    $tenant->delete();
});

/**
 * Adds a second sale on 2026-06-02 and cancels it, so the Sales Register
 * lists two invoices while its totals cover the one posted invoice only.
 */
function registerDownloadCancelSecondSale(Tenant $tenant): void
{
    $tenant->run(function () {
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

        Sale::post(
            ['customer_id' => Customer::factory()->create(['name' => 'Second Buyer'])->id, 'invoice_type' => 'full', 'date' => '2026-06-02', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => 500, 'discount' => 0]],
            $admin,
        )->cancel($admin, 'Recorded in error');
    });
}

/**
 * Swaps Dompdf for a fake that records the view and data handed to
 * Pdf::loadView() and streams a stub, so a test can read what the PDF was
 * built from without parsing compressed PDF bytes.
 */
function registerDownloadCapturePdf(): ArrayObject
{
    $captured = new ArrayObject;

    Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $view, array $data) use ($captured) {
        $captured['view'] = $view;
        $captured['data'] = $data;

        $fake = Mockery::mock();
        $fake->shouldReceive('setPaper')->andReturnSelf();
        $fake->shouldReceive('stream')->andReturn(response('%PDF-fake', 200, ['Content-Type' => 'application/pdf']));

        return $fake;
    });

    return $captured;
}

test('the sales register XML counts listed and posted rows apart and says issued, like the VAT books', function () {
    $domain = 'register-xml-posted-count.tenant-test';
    $tenant = registerDownloadTenant($domain);
    registerDownloadCancelSecondSale($tenant);

    $xml = simplexml_load_string($this->get("http://{$domain}/reports/sales-register/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());

    expect(count($xml->Rows->Invoice))->toBe(2)
        ->and((string) $xml->Rows->Invoice[0]->Entry)->toBe('issued')
        ->and((string) $xml->Rows->Invoice[1]->Entry)->toBe('cancelled')
        ->and((string) $xml->Totals->Count)->toBe('2')
        ->and((string) $xml->Totals->PostedCount)->toBe('1')
        // The cancelled 500 is listed but never totalled.
        ->and((string) $xml->Totals->Taxable_Amount)->toBe('1000.00')
        ->and((string) $xml->Totals->VAT_Amount)->toBe('130.00');

    $tenant->delete();
});

test('the unified VAT register XML carries no PostedCount, its totals cover every listed line', function () {
    $domain = 'register-xml-vat-no-posted.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $xml = simplexml_load_string($this->get("http://{$domain}/reports/vat-register/xml?from=2026-06-01&to=2026-06-30")->assertOk()->getContent());

    expect((string) $xml->Totals->Count)->toBe('2')
        ->and(isset($xml->Totals->PostedCount))->toBeFalse();

    $tenant->delete();
});

test('the register PDF lists at most PDF_ROW_CAP rows but totals and labels the whole register', function () {
    $domain = 'register-pdf-cap.tenant-test';
    $tenant = registerDownloadTenant($domain);
    registerDownloadCancelSecondSale($tenant);

    // Same controller, cap of one row, so two invoices are enough to cross it.
    app()->bind(RegisterDownloadController::class, fn ($app) => new class($app->make(SalesPurchaseReportController::class)) extends RegisterDownloadController
    {
        public const PDF_ROW_CAP = 1;
    });

    $captured = registerDownloadCapturePdf();

    $this->get("http://{$domain}/reports/sales-register/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    $data = $captured['data'];

    expect($captured['view'])->toBe('pdf.register')
        ->and($data['rows'])->toHaveCount(1)
        ->and($data['rows'][0]['status'])->toBe('posted')
        ->and($data['count'])->toBe(2)
        ->and($data['postedCount'])->toBe(1)
        ->and($data['summary'][0]['values']['taxable_amount'])->toBe('1000.00');

    $html = $tenant->run(fn () => view($captured['view'], $data)->render());

    expect($html)->toContain('Showing the first 1 of 2 rows - use the XML or Excel download for the full list.')
        ->and($html)->toContain('Total (1 posted of 2 rows listed)')
        ->and($html)->toContain('Issued');

    $tenant->delete();
});

test('the register PDF shows no cap note when every row fits', function () {
    $domain = 'register-pdf-uncapped.tenant-test';
    $tenant = registerDownloadTenant($domain);

    $captured = registerDownloadCapturePdf();

    $this->get("http://{$domain}/reports/sales-register/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    $html = $tenant->run(fn () => view($captured['view'], $captured['data'])->render());

    expect($captured['data']['rows'])->toHaveCount(1)
        ->and($html)->not->toContain('Showing the first')
        ->and($html)->toContain('Total (1 posted of 1 rows listed)');

    $tenant->delete();
});

test('the register search matches % and _ literally on screen and in every download', function () {
    $domain = 'register-search-wildcards.tenant-test';
    $tenant = registerDownloadTenant($domain);

    // The fixture customer is "Buyer <One>": a bare % or _ would match it as a wildcard.
    $sales = simplexml_load_string($this->get("http://{$domain}/reports/sales-register/xml?from=2026-06-01&to=2026-06-30&search=%25")->assertOk()->getContent());
    $purchases = simplexml_load_string($this->get("http://{$domain}/reports/purchase-register/xml?from=2026-06-01&to=2026-06-30&search=_")->assertOk()->getContent());
    $literal = simplexml_load_string($this->get("http://{$domain}/reports/sales-register/xml?from=2026-06-01&to=2026-06-30&search=".urlencode('Buyer <'))->assertOk()->getContent());

    expect(count($sales->Rows->Invoice))->toBe(0)
        ->and(count($purchases->Rows->Bill))->toBe(0)
        ->and(count($literal->Rows->Invoice))->toBe(1);

    $tenant->delete();
});
