<?php

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Tenant\Reports\BillItemLedgerController;
use App\Http\Controllers\Tenant\Reports\SalesPurchaseReportController;
use App\Models\Branch;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Branches\BranchFilter;
use App\Support\Money\Money;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Reports\BillItemLedger;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    auth()->forgetGuards();
    tenancy()->end();
});

dataset('bill ledgers', ['sales-ledger', 'purchase-ledger']);

/**
 * A tenant with an open year, Round Off switched on and an owner.
 *
 * @param  array<string, mixed>  $attributes
 */
function billLedgerTenant(string $domain, array $attributes = []): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Acme Co', ...$attributes]);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        CompanySetting::current()->update(['round_off_enabled' => true]);
        User::factory()->create(['email' => 'owner@example.com']);
    });

    return $tenant;
}

function billLedgerSignIn(string $domain, string $email = 'owner@example.com'): void
{
    test()->post("http://{$domain}/logout");
    test()->post("http://{$domain}/login", ['email' => $email, 'password' => 'password']);
}

function billLedgerParty(string $ledger, string $name): Customer|Supplier
{
    return $ledger === 'sales-ledger'
        ? Customer::factory()->create(['name' => $name])
        : Supplier::factory()->create(['name' => $name]);
}

function billLedgerItem(string $name, bool $vatable): Item
{
    return Item::factory()->create(['name' => $name, 'unit' => 'pcs', 'is_vatable' => $vatable, 'is_stockable' => false]);
}

/**
 * Posts a sale or a purchase, whichever the ledger lists. Runs inside the tenant.
 *
 * @param  array<string, mixed>  $header
 * @param  list<array<string, mixed>>  $lines
 */
function billLedgerPost(string $ledger, Customer|Supplier $party, array $header, array $lines): Sale|Purchase
{
    $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
    $header = ['date' => '2026-06-01', 'payment_mode' => 'cash', ...$header];

    return $ledger === 'sales-ledger'
        ? Sale::post(['customer_id' => $party->id, 'invoice_type' => 'full', ...$header], $lines, $owner)
        : Purchase::post(['supplier_id' => $party->id, ...$header], $lines, $owner);
}

/**
 * The register's posted totals for the same period. Runs inside the tenant.
 *
 * @return array<string, string>
 */
function billLedgerRegisterTotals(string $ledger, string $from = '2026-06-01', string $to = '2026-06-30'): array
{
    $register = app(SalesPurchaseReportController::class);

    return $ledger === 'sales-ledger'
        ? $register->salesRegisterPayload($from, $to, null, null, null, '', BranchFilter::inactive())['totals']
        : $register->purchaseRegisterPayload($from, $to, null, null, null, '', BranchFilter::inactive())['totals'];
}

function billLedgerUrl(string $domain, string $path, string $query = ''): string
{
    return "http://{$domain}/reports/{$path}?from=2026-06-01&to=2026-06-30{$query}";
}

/**
 * Swaps Dompdf for a fake that records the view and its data.
 */
function billLedgerCapturePdf(): ArrayObject
{
    $captured = new ArrayObject;

    Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $view, array $data) use ($captured) {
        $captured['view'] = $view;
        $captured['data'] = $data;

        $fake = Mockery::mock(Barryvdh\DomPDF\PDF::class);
        $fake->shouldReceive('stream')->andReturn(response('%PDF-fake', 200, ['Content-Type' => 'application/pdf']));

        return $fake;
    });

    return $captured;
}

test('a bill carries every item line with its entered unit, bonus, VAT and share of the bill discount', function (string $ledger) {
    $domain = "bill-{$ledger}-lines.tenant-test";
    $tenant = billLedgerTenant($domain);

    [$voucherNumber, $billNumber, $register] = $tenant->run(function () use ($ledger) {
        $cement = billLedgerItem('Cement', true);
        $box = ItemUnit::factory()->create(['item_id' => $cement->id, 'name' => 'Box', 'conversion_factor' => 12]);
        $rice = billLedgerItem('Rice', false);

        // Lines: 2 x 500.50 = 1001.00 less 1.00 = 1000.00 (VAT), 3 x 100 = 300.00 (exempt).
        // Bill discount 130 splits 100 / 30, so 900.00 taxable and 270.00 exempt;
        // VAT 117.00, Round Off 0.50, total 1287.50.
        $bill = billLedgerPost(
            $ledger,
            billLedgerParty($ledger, 'Ram Traders'),
            ['discount' => '130', 'round_off' => '0.50', ...($ledger === 'purchase-ledger' ? ['bill_number' => 'SUP-77'] : [])],
            [
                ['item_id' => $cement->id, 'item_unit_id' => $box->id, 'quantity' => 2, 'bonus_quantity' => 1, 'rate' => '500.50', 'discount' => '1'],
                ['item_id' => $rice->id, 'quantity' => 3, 'rate' => '100'],
            ],
        );

        return [
            $bill instanceof Purchase ? $bill->purchase_number : null,
            $bill instanceof Purchase ? 'SUP-77' : $bill->invoice_number,
            billLedgerRegisterTotals($ledger),
        ];
    });

    billLedgerSignIn($domain);

    $this->get(billLedgerUrl($domain, $ledger))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component($ledger === 'sales-ledger' ? 'Tenant/Reports/SalesLedger' : 'Tenant/Reports/PurchaseLedger')
            ->has('bills.data', 1)
            ->where('bills.data.0.sn', 1)
            ->where('bills.data.0.date', '2026-06-01')
            ->where('bills.data.0.voucher_number', $voucherNumber)
            ->where('bills.data.0.bill_number', $billNumber)
            ->where('bills.data.0.party', 'Ram Traders')
            ->where('bills.data.0.payment_mode', 'cash')
            ->where('bills.data.0.round_off', '0.50')
            ->where('bills.data.0.total', '1287.50')
            ->missing('bills.data.0.branch')
            ->has('bills.data.0.lines', 2)
            ->where('bills.data.0.lines.0', [
                'item' => 'Cement',
                'quantity' => '2.0000',
                'bonus_quantity' => '1.0000',
                'unit' => 'Box',
                'rate' => '500.5000',
                'vatable' => true,
                'vat_amount' => '117.00',
                'discount_amount' => '101.00',
                'total' => '1017.00',
            ])
            ->where('bills.data.0.lines.1', [
                'item' => 'Rice',
                'quantity' => '3.0000',
                'bonus_quantity' => '0.0000',
                'unit' => 'pcs',
                'rate' => '100.0000',
                'vatable' => false,
                'vat_amount' => '0.00',
                'discount_amount' => '30.00',
                'total' => '270.00',
            ])
            ->where('totals.count', 1)
            ->where('totals.vat_amount', '117.00')
            ->where('totals.discount_amount', '131.00')
            ->where('totals.items_total', '1287.00')
            ->where('totals.round_off', '0.50')
            ->where('totals.total', $register['total'])
            ->where('parties', fn ($parties) => collect($parties)->contains('name', 'Ram Traders'))
            ->where('partyId', null)
            ->where('storeId', null)
            ->where('paymentMode', null)
            ->where('perPage', 20)
            ->where('branchReport', null)
        );

    $tenant->delete();
})->with('bill ledgers');

test('uneven splits still tie to the bill and to the register to the paisa, cancelled bills left out', function (string $ledger) {
    $tenant = billLedgerTenant("bill-{$ledger}-tie.tenant-test");

    $tenant->run(function () use ($ledger) {
        $party = billLedgerParty($ledger, 'Ram Traders');
        $vatable = billLedgerItem('Cement', true);
        $exempt = billLedgerItem('Rice', false);
        $lines = [
            ['item_id' => $vatable->id, 'quantity' => '1.335', 'rate' => '33.33'],
            ['item_id' => $vatable->id, 'quantity' => '1', 'rate' => '33.33', 'discount' => '0.05'],
            ['item_id' => $exempt->id, 'quantity' => '7', 'rate' => '1.4286'],
            ['item_id' => $vatable->id, 'quantity' => '1', 'rate' => '33.34'],
        ];

        billLedgerPost($ledger, $party, ['discount' => '10', 'round_off' => '-0.07'], $lines);
        // TDS on a purchase is withheld from the settlement, never from the bill's total.
        billLedgerPost($ledger, $party, [
            'date' => '2026-06-02', 'payment_mode' => 'credit', 'discount' => '7', 'discount_type' => 'percentage',
            ...($ledger === 'purchase-ledger' ? ['tds_rate' => '1.5'] : []),
        ], $lines);
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        billLedgerPost($ledger, $party, ['date' => '2026-06-03'], $lines)->cancel($owner, 'Recorded in error');

        $report = new BillItemLedger($ledger, '2026-06-01', '2026-06-30', null, null, null, BranchFilter::inactive());
        $bills = iterator_to_array($report->bills(), false);
        $totals = $report->totals();
        $register = billLedgerRegisterTotals($ledger);

        expect(array_column($bills, 'date'))->toBe(['2026-06-01', '2026-06-02'])
            ->and(array_column($bills, 'sn'))->toBe([1, 2]);

        foreach ($bills as $bill) {
            expect(Money::sum(array_column($bill['lines'], 'total'))->plus($bill['round_off'])->toString())->toBe($bill['total']);
        }

        expect($totals['count'])->toBe(2)
            ->and($totals['vat_amount'])->toBe($register['vat_amount'])
            ->and($totals['round_off'])->toBe($register['round_off'])->toBe('-0.07')
            ->and($totals['total'])->toBe($register['total'])
            ->and($totals['items_total'])->toBe(Money::of($register['subtotal'])->plus($register['vat_amount'])->toString());

        // The totals come from the stored bill amounts; the listed lines add up to the same.
        $listed = collect($bills)->flatMap(fn (array $bill): array => $bill['lines']);

        foreach (['vat_amount' => 'vat_amount', 'discount_amount' => 'discount_amount', 'total' => 'items_total'] as $column => $key) {
            expect(Money::sum($listed->pluck($column))->toString())->toBe($totals[$key]);
        }
    });

    $tenant->delete();
})->with('bill ledgers');

test('the party, store and payment filters narrow the bills and the totals', function (string $ledger) {
    $domain = "bill-{$ledger}-filters.tenant-test";
    $tenant = billLedgerTenant($domain);

    [$partyId, $storeId] = $tenant->run(function () use ($ledger) {
        $item = billLedgerItem('Rice', false);
        $ram = billLedgerParty($ledger, 'Ram Traders');
        $sita = billLedgerParty($ledger, 'Sita Stores');
        $second = Store::factory()->create(['name' => 'Second Store']);
        $line = fn (int $rate): array => [['item_id' => $item->id, 'quantity' => 1, 'rate' => $rate]];

        billLedgerPost($ledger, $ram, [], $line(100));
        billLedgerPost($ledger, $sita, ['payment_mode' => 'credit'], $line(200));
        billLedgerPost($ledger, $ram, ['store_id' => $second->id], $line(400));
        billLedgerPost($ledger, $ram, ['date' => '2026-07-01'], $line(800));

        return [$sita->id, $second->id];
    });

    billLedgerSignIn($domain);

    $partyKey = $ledger === 'sales-ledger' ? 'customer_id' : 'supplier_id';

    foreach ([
        '' => [3, '700.00'],
        "&{$partyKey}={$partyId}" => [1, '200.00'],
        "&store_id={$storeId}" => [1, '400.00'],
        '&payment_mode=credit' => [1, '200.00'],
        '&payment_mode=cash' => [2, '500.00'],
        '&payment_mode=bank' => [0, '0.00'],
    ] as $query => [$count, $total]) {
        $this->get(billLedgerUrl($domain, $ledger, $query))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('bills.data', $count)
                ->where('totals.count', $count)
                ->where('totals.total', $total)
                ->where('totals.items_total', $total)
            );
    }

    $tenant->delete();
})->with('bill ledgers');

test('pages hold whole bills, serials continue and the totals cover the whole range', function (string $ledger) {
    $domain = "bill-{$ledger}-pages.tenant-test";
    $tenant = billLedgerTenant($domain);

    $tenant->run(function () use ($ledger) {
        $party = billLedgerParty($ledger, 'Ram Traders');
        $item = billLedgerItem('Rice', false);

        foreach (range(1, 21) as $number) {
            billLedgerPost($ledger, $party, [], [
                ['item_id' => $item->id, 'quantity' => 1, 'rate' => 10],
                ['item_id' => $item->id, 'quantity' => 1, 'rate' => $number],
            ]);
        }
    });

    billLedgerSignIn($domain);

    // 21 x 10 + (1 + ... + 21) = 210 + 231.
    $this->get(billLedgerUrl($domain, $ledger, '&per_page=20'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('bills.data', 20)
            ->where('bills.total', 21)
            ->where('bills.data.19.sn', 20)
            ->where('totals.count', 21)
            ->where('totals.total', '441.00')
        );

    $this->get(billLedgerUrl($domain, $ledger, '&per_page=20&page=2'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('bills.data', 1)
            ->where('bills.data.0.sn', 21)
            ->where('bills.data.0.total', '31.00')
            ->has('bills.data.0.lines', 2)
            ->where('bills.prev_page_url', fn (?string $url) => str_contains((string) $url, 'per_page=20') && str_contains((string) $url, 'from=2026-06-01'))
            ->where('totals.count', 21)
            ->where('totals.total', '441.00')
        );

    // Past the end (bills cancelled meanwhile): the last page, not an empty one.
    $this->get(billLedgerUrl($domain, $ledger, '&per_page=20&page=9'))
        ->assertInertia(fn ($page) => $page->has('bills.data', 1)->where('bills.current_page', 2)->where('bills.data.0.sn', 21));

    $this->get(billLedgerUrl($domain, $ledger, '&per_page=40'))
        ->assertInertia(fn ($page) => $page->has('bills.data', 21)->where('perPage', 40));

    $tenant->delete();
})->with('bill ledgers');

test('invalid filters are rejected', function (string $ledger) {
    $domain = "bill-{$ledger}-invalid.tenant-test";
    $tenant = billLedgerTenant($domain);

    billLedgerSignIn($domain);

    $base = "http://{$domain}/reports/{$ledger}";
    $partyKey = $ledger === 'sales-ledger' ? 'customer_id' : 'supplier_id';

    foreach ([
        'from=2026-06-30&to=2026-06-01' => 'to',
        'from=2026-06-01' => 'to',
        'to=2026-06-30' => 'from',
        'from=01/06/2026&to=2026-06-30' => 'from',
        "{$partyKey}=999999" => $partyKey,
        'store_id=999999' => 'store_id',
        'payment_mode=cheque' => 'payment_mode',
        'per_page=33' => 'per_page',
        'page=0' => 'page',
    ] as $query => $field) {
        $this->getJson("{$base}?{$query}")->assertStatus(422)->assertJsonValidationErrors($field);
    }

    $this->getJson("{$base}/csv?payment_mode=cheque")->assertStatus(422);

    // In the browser: back to the clean page with the message, never to the same bad URL.
    $this->from("{$base}?{$partyKey}=999999")->get("{$base}?{$partyKey}=999999")
        ->assertRedirect($base)
        ->assertSessionHasErrors($partyKey);

    // No range at all: the open fiscal year.
    $this->get($base)->assertOk()->assertInertia(fn ($page) => $page
        ->where('from', '2026-01-01')
        ->where('to', '2026-12-31')
        ->has('bills.data', 0)
        ->where('totals.count', 0)
        ->where('totals.total', '0.00')
    );

    $tenant->delete();
})->with('bill ledgers');

test('the Excel, CSV and PDF downloads work and the CSV lists every item line', function (string $ledger) {
    $domain = "bill-{$ledger}-files.tenant-test";
    $tenant = billLedgerTenant($domain);

    $tenant->run(fn () => billLedgerPost($ledger, billLedgerParty($ledger, 'Sita Stores'), ['payment_mode' => 'credit'], [
        ['item_id' => billLedgerItem('Sugar', false)->id, 'quantity' => 1, 'rate' => 70],
    ]));
    $tenant->run(fn () => billLedgerPost($ledger, billLedgerParty($ledger, 'Ram Traders'), [], [
        ['item_id' => billLedgerItem('Cement', true)->id, 'quantity' => 1, 'rate' => 100],
        ['item_id' => billLedgerItem('Rice', false)->id, 'quantity' => 1, 'rate' => 50],
        ['item_id' => billLedgerItem('=1+1 नुन', false)->id, 'quantity' => 1, 'rate' => 5],
    ]));

    billLedgerSignIn($domain);

    $name = "{$ledger}-2026-06-01-to-2026-06-30";

    $xlsx = $this->get(billLedgerUrl($domain, "{$ledger}/export"))->assertOk();
    expect($xlsx->headers->get('Content-Disposition'))->toContain("{$name}.xlsx");

    $csv = $this->get(billLedgerUrl($domain, "{$ledger}/csv", '&payment_mode=cash'))->assertOk();
    $content = $csv->streamedContent();

    expect($csv->headers->get('Content-Disposition'))->toContain("{$name}.csv")
        ->and($content)->toContain('Cement')
        ->and($content)->toContain('Rice')
        ->and($content)->toContain('Payment mode: Cash')
        // Never a live formula, and marked as UTF-8 for Excel.
        ->and($content)->toContain("'=1+1 नुन")
        ->and($content)->toStartWith("\xEF\xBB\xBF")
        ->and($content)->toContain('168');

    // With Nepali text the browser prints it, since dompdf cannot shape Devanagari.
    $page = $this->get(billLedgerUrl($domain, "{$ledger}/pdf"))->assertOk();
    expect($page->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($page->getContent())->toContain('नुन')->toContain('/js/print-bill.js');

    $pdf = $this->get(billLedgerUrl($domain, "{$ledger}/pdf", '&payment_mode=credit'))->assertOk();

    expect($pdf->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($pdf->headers->get('Content-Disposition'))->toContain("{$name}.pdf");

    $tenant->delete();
})->with('bill ledgers');

test('an edited purchase keeps its own number, not the replacement voucher number', function () {
    // Only a bill of the current BS month can be edited.
    $this->travelTo('2026-06-05 10:00:00');
    $tenant = billLedgerTenant('bill-ledger-edited.tenant-test');

    $tenant->run(function () {
        $supplier = billLedgerParty('purchase-ledger', 'Ram Traders');
        $item = billLedgerItem('Rice', false);
        $line = fn (int $rate): array => [['item_id' => $item->id, 'quantity' => 1, 'rate' => $rate]];

        $first = billLedgerPost('purchase-ledger', $supplier, [], $line(100));
        $second = billLedgerPost('purchase-ledger', $supplier, [], $line(200));
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $second->amend(['supplier_id' => $supplier->id, 'date' => '2026-06-01', 'payment_mode' => 'cash'], $line(250), $owner);

        $report = new BillItemLedger('purchase-ledger', '2026-06-01', '2026-06-30', null, null, null, BranchFilter::inactive());
        $bills = iterator_to_array($report->bills(), false);

        expect(array_column($bills, 'voucher_number'))->toBe([$first->purchase_number, $second->purchase_number])
            ->and(array_column(app(SalesPurchaseReportController::class)->purchaseRegisterPayload('2026-06-01', '2026-06-30', null, null, null, '', BranchFilter::inactive())['rows']->all(), 'voucher_number'))
            ->toBe([$first->purchase_number, $second->purchase_number])
            ->and($bills[1]['lines'])->toHaveCount(1)
            ->and($bills[1]['total'])->toBe('250.00')
            ->and($report->totals()['total'])->toBe('350.00');
    });

    $tenant->delete();
});

test('the PDF keeps whole bills within the line cap while its totals cover them all', function () {
    $domain = 'bill-ledger-pdf-cap.tenant-test';
    $tenant = billLedgerTenant($domain);

    $customerId = $tenant->run(function () {
        $customer = billLedgerParty('sales-ledger', 'Ram Traders');
        $item = billLedgerItem('Rice', false);
        $lines = array_fill(0, 2, ['item_id' => $item->id, 'quantity' => 1, 'rate' => 50]);

        billLedgerPost('sales-ledger', $customer, [], $lines);
        billLedgerPost('sales-ledger', $customer, ['date' => '2026-06-02'], $lines);

        // Exactly at the cap fits; a first bill over the cap is still listed.
        $report = new BillItemLedger('sales-ledger', '2026-06-01', '2026-06-30', null, null, null, BranchFilter::inactive());
        expect($report->billsWithinLineCap(4))->toHaveCount(2)
            ->and($report->billsWithinLineCap(1))->toHaveCount(1);

        return $customer->id;
    });

    billLedgerSignIn($domain);

    // Same controller, cap of three lines: the second two-line bill would cross it.
    app()->bind(BillItemLedgerController::class, fn () => new class extends BillItemLedgerController
    {
        public const PDF_LINE_CAP = 3;
    });

    $captured = billLedgerCapturePdf();

    $this->get(billLedgerUrl($domain, 'sales-ledger/pdf', "&customer_id={$customerId}"))->assertOk();

    $data = $captured['data'];

    expect($captured['view'])->toBe('pdf.bill-item-ledger')
        ->and($data['title'])->toBe('Sales Ledger')
        ->and($data['bills'])->toHaveCount(1)
        ->and($data['bills'][0]['lines'])->toHaveCount(2)
        ->and($data['count'])->toBe(2)
        ->and($data['totals']['total'])->toBe('200.00')
        ->and($data['filterLabels'])->toBe(['Customer: Ram Traders']);

    expect($tenant->run(fn () => view($captured['view'], $data)->render()))->toContain('Showing the first 1 of 2 bills');

    $tenant->delete();
});

test('each ledger needs its own view permission and its downloads the export permission too', function (string $ledger) {
    $domain = "bill-{$ledger}-gates.tenant-test";
    $tenant = billLedgerTenant($domain);
    [$own, $other] = $ledger === 'sales-ledger' ? ['sales_reports', 'purchase_reports'] : ['purchase_reports', 'sales_reports'];

    $tenant->run(function () use ($own, $other) {
        userWithPermissions(["{$other}.view", "{$other}.export"])->forceFill(['email' => 'other@example.com'])->save();
        userWithPermissions(["{$own}.view"])->forceFill(['email' => 'viewer@example.com'])->save();
        userWithPermissions(["{$own}.view", "{$own}.export"])->forceFill(['email' => 'exporter@example.com'])->save();
    });

    billLedgerSignIn($domain, 'other@example.com');
    $this->get(billLedgerUrl($domain, $ledger))->assertForbidden();
    $this->get(billLedgerUrl($domain, "{$ledger}/csv"))->assertForbidden();

    billLedgerSignIn($domain, 'viewer@example.com');
    $this->get(billLedgerUrl($domain, $ledger))->assertOk();

    foreach (['export', 'csv', 'pdf'] as $download) {
        $this->get(billLedgerUrl($domain, "{$ledger}/{$download}"))->assertForbidden();
    }

    billLedgerSignIn($domain, 'exporter@example.com');
    $this->get(billLedgerUrl($domain, "{$ledger}/csv"))->assertOk();

    $tenant->delete();
})->with('bill ledgers');

test('bills follow the branch filter, and a restricted user only ever sees their own branch', function (string $ledger) {
    $domain = "bill-{$ledger}-branches.tenant-test";
    $tenant = billLedgerTenant($domain, ['enabled_modules' => array_keys(PermissionCatalog::modules())]);

    [$branchId, $mainStoreId] = $tenant->run(function () use ($ledger) {
        $mainStore = Store::query()->where('name', 'Main Store')->firstOrFail();
        $pokhara = Branch::factory()->create(['name' => 'Pokhara']);
        $store = Store::factory()->create(['name' => 'Pokhara Store', 'branch_id' => $pokhara->id]);
        $party = billLedgerParty($ledger, 'Ram Traders');
        $item = billLedgerItem('Rice', false);

        billLedgerPost($ledger, $party, ['store_id' => $mainStore->id], [['item_id' => $item->id, 'quantity' => 1, 'rate' => 100]]);
        billLedgerPost($ledger, $party, ['store_id' => $store->id], [['item_id' => $item->id, 'quantity' => 1, 'rate' => 200]]);

        $restricted = User::factory()->create(['email' => 'pokhara@example.com', 'role_id' => Role::where('slug', 'admin')->value('id')]);
        $restricted->forceFill(['all_branches' => false, 'default_branch_id' => $pokhara->id])->save();
        $restricted->branches()->attach($pokhara->id);

        return [$pokhara->id, $mainStore->id];
    });

    billLedgerSignIn($domain);

    $this->get(billLedgerUrl($domain, $ledger))->assertInertia(fn ($page) => $page
        ->has('bills.data', 2)
        ->where('bills.data.1.branch', 'Pokhara')
        ->where('totals.total', '300.00')
    );
    // A store outside the chosen branch is dropped, never mixed in.
    $this->get(billLedgerUrl($domain, $ledger, "&branches[]={$branchId}&store_id={$mainStoreId}"))->assertInertia(fn ($page) => $page
        ->has('bills.data', 1)
        ->where('bills.data.0.branch', 'Pokhara')
        ->where('storeId', null)
        ->where('totals.total', '200.00')
    );

    billLedgerSignIn($domain, 'pokhara@example.com');

    $this->get(billLedgerUrl($domain, $ledger))->assertInertia(fn ($page) => $page
        ->has('bills.data', 1)
        ->where('totals.count', 1)
        ->where('totals.total', '200.00')
    );

    $tenant->delete();
})->with('bill ledgers');
