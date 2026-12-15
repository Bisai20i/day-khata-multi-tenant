<?php

use App\Http\Controllers\Tenant\Reports\Schedule5Controller;
use App\Models\Tenant;
use App\Support\Reports\Schedule5Report;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tenant\Cbms\CbmsTestKit;

/**
 * The Schedule 5 PDF lists at most Schedule5Controller::PDF_ROW_CAP bills
 * (Dompdf cost grows with every row) while its totals still cover the whole
 * filtered set, and the sheet says so. The page, Excel and XML are never
 * capped (covered in Cbms/Schedule5MasterBillTest).
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    CbmsTestKit::freezeTime();
});

afterEach(function () {
    tenancy()->end();
    Carbon::setTestNow();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

test('the Schedule 5 PDF lists at most PDF_ROW_CAP bills but totals every bill', function () {
    $domain = 'schedule5-pdf-cap.tenant-test';
    $tenant = CbmsTestKit::tenant($domain, ['cbms_enabled' => false]);

    $tenant->run(function (): void {
        CbmsTestKit::postSale(['date' => '2026-06-01'], '1000');
        CbmsTestKit::postSale(['date' => '2026-06-02'], '500');
    });

    test()->post("http://{$domain}/login", ['email' => CbmsTestKit::OWNER_EMAIL, 'password' => 'password']);

    // Same controller, cap of one bill, so two invoices are enough to cross it.
    app()->bind(Schedule5Controller::class, fn ($app) => new class($app->make(Schedule5Report::class)) extends Schedule5Controller
    {
        public const PDF_ROW_CAP = 1;
    });

    $captured = new ArrayObject;

    Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $view, array $data) use ($captured) {
        $captured['view'] = $view;
        $captured['data'] = $data;

        $fake = Mockery::mock();
        $fake->shouldReceive('setPaper')->andReturnSelf();
        $fake->shouldReceive('stream')->andReturn(response('%PDF-fake', 200, ['Content-Type' => 'application/pdf']));

        return $fake;
    });

    $this->get("http://{$domain}/reports/schedule-5/pdf?from=2026-06-01&to=2026-06-30")->assertOk();

    $data = $captured['data'];

    expect($captured['view'])->toBe('pdf.schedule5')
        ->and($data['report']['rows'])->toHaveCount(1)
        // Oldest first: the listed bill is the 2026-06-01 one.
        ->and($data['report']['rows'][0]['taxable_amount'])->toBe('1000.00')
        ->and($data['rowCount'])->toBe(2)
        // Both invoices are totalled even though only the first is listed.
        ->and($data['report']['totals']['invoices']['count'])->toBe(2)
        ->and($data['report']['totals']['invoices']['taxable_amount'])->toBe('1500.00')
        ->and($data['report']['totals']['invoices']['tax_amount'])->toBe('195.00');

    $html = $tenant->run(fn () => view($captured['view'], $data)->render());

    expect($html)->toContain('Showing the first 1 of 2 bills - use the Excel or XML download for the full list.')
        ->and($html)->toContain('The totals below cover all 2 bills.');
});
