<?php

use App\Models\CbmsInvoiceLog;
use App\Models\MasterBill;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Tenant\Cbms\CbmsTestKit;

/**
 * Stored Schedule 5 (`master_bills`, IRD rule 6(ङ)) and its report at
 * /reports/schedule-5 (page, Excel, PDF, XML). Issued bills get a row on
 * issue; cancelled and credit-noted bills stay listed but flagged inactive
 * and are left out of the totals. CBMS is off here (IRD mode on) so the
 * rows' sync columns only move when a log is written by hand.
 *
 * Fixture (all June 2026, inside FY1):
 *  - A, 2026-06-01: 1 x 1000 to "Active & Sons <Ltd>" - active.
 *  - B, 2026-06-05: 1 x 500 to "Cancelled Buyer" - cancelled.
 *  - C, 2026-06-10: 1 x 200 to "Noted Buyer" - cancelled by a credit note
 *    (credit_note_kind 'cancellation'), which is the fourth row, active.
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

/**
 * @return array{tenant: Tenant, a: int, b: int, c: int, note: int}
 */
function cbmsTSchedule5Tenant(string $domain): array
{
    $tenant = CbmsTestKit::tenant($domain, ['cbms_enabled' => false]);

    $ids = $tenant->run(function (): array {
        $a = CbmsTestKit::postSale(['date' => '2026-06-01'], '1000', ['name' => 'Active & Sons <Ltd>', 'tpin' => '301234567']);
        $b = CbmsTestKit::postSale(['date' => '2026-06-05'], '500', ['name' => 'Cancelled Buyer']);
        $c = CbmsTestKit::postSale(['date' => '2026-06-10'], '200', ['name' => 'Noted Buyer']);

        $b->cancel(CbmsTestKit::owner(), 'Customer changed their mind');
        $note = CbmsTestKit::postReturn($c, ['credit_note_kind' => 'cancellation', 'reason' => 'Wrong goods billed']);

        return ['a' => (int) $a->id, 'b' => (int) $b->id, 'c' => (int) $c->id, 'note' => (int) $note->id];
    });

    return ['tenant' => $tenant] + $ids;
}

function cbmsTSchedule5Login(string $domain, string $email): void
{
    test()->post("http://{$domain}/logout");
    test()->post("http://{$domain}/login", ['email' => $email, 'password' => 'password']);
}

test('issuing, cancelling and credit-noting bills keeps every Schedule 5 row with its active flag', function () {
    $fixture = cbmsTSchedule5Tenant('schedule5-rows.tenant-test');

    $fixture['tenant']->run(function () use ($fixture): void {
        $bills = MasterBill::withoutGlobalScopes();

        expect((clone $bills)->count())->toBe(4);

        $a = (clone $bills)->where('sale_id', $fixture['a'])->sole();
        $b = (clone $bills)->where('sale_id', $fixture['b'])->sole();
        $c = (clone $bills)->where('sale_id', $fixture['c'])->sole();
        $note = (clone $bills)->where('sales_return_id', $fixture['note'])->sole();

        expect($a->document_type)->toBe(MasterBill::DOCUMENT_INVOICE)
            ->and($a->bill_no)->not->toBeEmpty()
            ->and($a->customer_name)->toBe('Active & Sons <Ltd>')
            ->and($a->customer_pan)->toBe('301234567')
            ->and($a->bill_date->toDateString())->toBe('2026-06-01')
            ->and($a->bill_date_bs)->toBe('2083-02-18')
            ->and($a->fiscal_year_bs)->toBe(CbmsTestKit::FISCAL_YEAR_BS)
            ->and($a->amount)->toBe('1000.00')
            ->and($a->discount)->toBe('0.00')
            ->and($a->taxable_amount)->toBe('1000.00')
            ->and($a->non_taxable_amount)->toBe('0.00')
            ->and($a->export_amount)->toBe('0.00')
            ->and($a->tax_amount)->toBe('130.00')
            ->and($a->total_amount)->toBe('1130.00')
            ->and($a->payment_method)->toBe('credit')
            ->and($a->entered_by_name)->not->toBeNull()
            ->and($a->is_bill_printed)->toBeFalse()
            ->and($a->sync_with_ird)->toBeFalse()
            ->and($a->is_bill_active)->toBeTrue()
            ->and($a->inactive_reason)->toBeNull();

        expect($b->is_bill_active)->toBeFalse()
            ->and($b->inactive_reason)->toBe(MasterBill::INACTIVE_CANCELLED)
            ->and($b->cancel_reason)->toBe('Customer changed their mind')
            ->and($b->total_amount)->toBe('565.00');

        expect($c->is_bill_active)->toBeFalse()
            ->and($c->inactive_reason)->toBe(MasterBill::INACTIVE_CREDIT_NOTED)
            ->and($note->document_type)->toBe(MasterBill::DOCUMENT_CREDIT_NOTE)
            ->and($note->ref_bill_no)->toBe($c->bill_no)
            ->and($note->is_bill_active)->toBeTrue()
            ->and($note->total_amount)->toBe('226.00')
            ->and($c->cancel_reason)->toContain($note->bill_no);
    });
});

test('the page lists inactive bills but leaves them out of the totals', function () {
    $fixture = cbmsTSchedule5Tenant('schedule5-page.tenant-test');
    cbmsTSchedule5Login('schedule5-page.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $this->get('http://schedule5-page.tenant-test/reports/schedule-5?from=2026-06-01&to=2026-06-30')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Tenant/Reports/Schedule5')
            ->has('report.rows', 4)
            ->where('report.totals.inactive_count', 2)
            ->where('report.totals.invoices.count', 1)
            ->where('report.totals.invoices.taxable_amount', '1000.00')
            ->where('report.totals.invoices.tax_amount', '130.00')
            ->where('report.totals.invoices.total_amount', '1130.00')
            ->where('report.totals.credit_notes.count', 1)
            ->where('report.totals.credit_notes.total_amount', '226.00')
            ->where('filters.from', '2026-06-01')
            ->where('filters.to', '2026-06-30'));
});

test('the filters narrow the rows by type, active state, sync state, search and period', function () {
    $fixture = cbmsTSchedule5Tenant('schedule5-filters.tenant-test');

    // A sent CBMS log marks bill A synced through the observer.
    $fixture['tenant']->run(fn () => CbmsInvoiceLog::factory()->create([
        'sale_id' => $fixture['a'], 'status' => CbmsInvoiceLog::STATUS_SENT, 'sent_at' => now(),
    ]));

    cbmsTSchedule5Login('schedule5-filters.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $rowCount = function (string $query): int {
        $rows = $this->get("http://schedule5-filters.tenant-test/reports/schedule-5?from=2026-06-01&to=2026-06-30&{$query}")
            ->assertOk()
            ->inertiaProps('report.rows');

        return count($rows);
    };

    expect($rowCount('document_type=credit_note'))->toBe(1)
        ->and($rowCount('document_type=invoice'))->toBe(3)
        ->and($rowCount('status=inactive'))->toBe(2)
        ->and($rowCount('status=active'))->toBe(2)
        ->and($rowCount('sync=synced'))->toBe(1)
        ->and($rowCount('sync=unsynced'))->toBe(3)
        ->and($rowCount('search=Cancelled'))->toBe(1)
        ->and($rowCount('search=301234567'))->toBe(1);

    $this->get('http://schedule5-filters.tenant-test/reports/schedule-5?from=2026-06-02&to=2026-06-09')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('report.rows', 1)
            ->where('report.rows.0.customer_name', 'Cancelled Buyer')
            ->where('report.rows.0.is_bill_active', false)
            ->where('report.totals.invoices.count', 0)
            ->where('report.totals.invoices.total_amount', '0.00')
            ->where('report.totals.inactive_count', 1));
});

test('search treats % and _ as literal characters on every database', function () {
    $fixture = cbmsTSchedule5Tenant('schedule5-search-escape.tenant-test');

    $fixture['tenant']->run(fn () => CbmsTestKit::postSale(['date' => '2026-06-12'], '100', ['name' => '50% Off_Traders!']));

    cbmsTSchedule5Login('schedule5-search-escape.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $rowCount = function (string $search): int {
        $rows = $this->get('http://schedule5-search-escape.tenant-test/reports/schedule-5?from=2026-06-01&to=2026-06-30&search='.rawurlencode($search))
            ->assertOk()
            ->inertiaProps('report.rows');

        return count($rows);
    };

    // An unescaped '_' would match any one character (every row), an
    // unescaped '%' anything; without an ESCAPE clause SQLite would match
    // nothing for the escaped pattern.
    expect($rowCount('50% Off'))->toBe(1)
        ->and($rowCount('_'))->toBe(1)
        ->and($rowCount('%'))->toBe(1)
        ->and($rowCount('Off_Traders!'))->toBe(1)
        ->and($rowCount('Off%Traders'))->toBe(0)
        ->and($rowCount('!'))->toBe(1);
});

test('a malformed or reversed range and unknown options are rejected', function () {
    cbmsTSchedule5Tenant('schedule5-validation.tenant-test');
    cbmsTSchedule5Login('schedule5-validation.tenant-test', CbmsTestKit::OWNER_EMAIL);
    $base = 'http://schedule5-validation.tenant-test/reports/schedule-5';

    $this->get("{$base}?from=2026-06-30&to=2026-06-01")->assertSessionHasErrors('to');
    $this->get("{$base}?from=2026-06-01")->assertSessionHasErrors('to');
    $this->get("{$base}?document_type=receipt")->assertSessionHasErrors('document_type');
    $this->get("{$base}?status=deleted")->assertSessionHasErrors('status');
    $this->get("{$base}/xml?sync=maybe")->assertSessionHasErrors('sync');
});

test('the Excel download is a real xlsx named after the period', function () {
    cbmsTSchedule5Tenant('schedule5-excel.tenant-test');
    cbmsTSchedule5Login('schedule5-excel.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $this->get('http://schedule5-excel.tenant-test/reports/schedule-5/export?from=2026-06-01&to=2026-06-30')
        ->assertOk()
        ->assertDownload('schedule5-2026-06-01-2026-06-30.xlsx');
});

test('the PDF streams for the period', function () {
    cbmsTSchedule5Tenant('schedule5-pdf.tenant-test');
    cbmsTSchedule5Login('schedule5-pdf.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $response = $this->get('http://schedule5-pdf.tenant-test/reports/schedule-5/pdf?from=2026-06-01&to=2026-06-30')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain('schedule5-2026-06-01-2026-06-30.pdf')
        ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
});

test('the XML download is well-formed, escapes buyer text and carries the active flags and totals', function () {
    cbmsTSchedule5Tenant('schedule5-xml.tenant-test');
    cbmsTSchedule5Login('schedule5-xml.tenant-test', CbmsTestKit::OWNER_EMAIL);

    $response = $this->get('http://schedule5-xml.tenant-test/reports/schedule-5/xml?from=2026-06-01&to=2026-06-30')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/xml')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment; filename="schedule5-2026-06-01-2026-06-30.xml"');

    $xml = simplexml_load_string((string) $response->getContent());

    expect($xml)->not->toBeFalse()
        ->and($xml->getName())->toBe('Schedule5')
        ->and((string) $xml->Header->CompanyPAN)->toBe(CbmsTestKit::SELLER_PAN)
        ->and((string) $xml->Header->Filters->From)->toBe('2026-06-01')
        ->and((string) $xml->Header->Filters->To)->toBe('2026-06-30')
        ->and(count($xml->MasterBills->MasterBill))->toBe(4);

    $byBuyer = [];

    foreach ($xml->MasterBills->MasterBill as $bill) {
        $byBuyer[(string) $bill->Customer_Name.'|'.(string) $bill->Document_Type] = $bill;
    }

    $active = $byBuyer['Active & Sons <Ltd>|invoice'];
    $cancelled = $byBuyer['Cancelled Buyer|invoice'];
    $note = $byBuyer['Noted Buyer|credit_note'];

    expect((string) $active->Bill_Date)->toBe('2083-02-18')
        ->and((string) $active->Fiscal_Year)->toBe(CbmsTestKit::FISCAL_YEAR_BS)
        ->and((string) $active->Taxable_Amount)->toBe('1000.00')
        ->and((string) $active->Tax_Amount)->toBe('130.00')
        ->and((string) $active->Total_Amount)->toBe('1130.00')
        ->and((string) $active->Is_Bill_Active)->toBe('1')
        ->and((string) $active->Sync_with_IRD)->toBe('0')
        ->and((string) $cancelled->Is_Bill_Active)->toBe('0')
        ->and((string) $cancelled->Inactive_Reason)->toBe(MasterBill::INACTIVE_CANCELLED)
        ->and((string) $note->Ref_Bill_No)->not->toBe('')
        ->and((string) $xml->Totals->Invoices->Count)->toBe('1')
        ->and((string) $xml->Totals->Invoices->Total_Amount)->toBe('1130.00')
        ->and((string) $xml->Totals->CreditNotes->Count)->toBe('1')
        ->and((string) $xml->Totals->CreditNotes->Total_Amount)->toBe('226.00')
        ->and((string) $xml->Totals->InactiveCount)->toBe('2');

    // The raw body escapes the markup in the buyer name.
    expect((string) $response->getContent())->toContain('Active &amp; Sons &lt;Ltd&gt;');
});

test('tax_reports.view opens the page, the downloads also need tax_reports.export', function () {
    $domain = 'schedule5-permissions.tenant-test';
    $fixture = cbmsTSchedule5Tenant($domain);

    $fixture['tenant']->run(function (): void {
        userWithPermissions(['tax_reports.view'])->forceFill(['email' => 'view-only@example.com'])->save();
        userWithPermissions(['tax_reports.view', 'tax_reports.export'])->forceFill(['email' => 'exporter@example.com'])->save();
        userWithPermissions(['customers.view'])->forceFill(['email' => 'no-tax@example.com'])->save();
    });

    $query = '?from=2026-06-01&to=2026-06-30';
    $base = "http://{$domain}/reports/schedule-5";

    cbmsTSchedule5Login($domain, 'view-only@example.com');
    $this->get($base.$query)->assertOk();
    $this->get("{$base}/export{$query}")->assertForbidden();
    $this->get("{$base}/pdf{$query}")->assertForbidden();
    $this->get("{$base}/xml{$query}")->assertForbidden();

    cbmsTSchedule5Login($domain, 'exporter@example.com');
    $this->get($base.$query)->assertOk();
    $this->get("{$base}/xml{$query}")->assertOk();

    cbmsTSchedule5Login($domain, 'no-tax@example.com');
    $this->get($base.$query)->assertForbidden();
    $this->get("{$base}/xml{$query}")->assertForbidden();
});
