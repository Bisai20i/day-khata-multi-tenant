<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Exports\BillItemLedgerExport;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Support\Branches\BranchFilter;
use App\Support\Branches\BranchStock;
use App\Support\NepaliCalendar;
use App\Support\Reports\BillItemLedger;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sales Ledger and Purchase Ledger: one row per posted bill with all of its
 * item lines (quantity, rate, VAT, discount, total). See BillItemLedger for
 * the figures. `$ledger` is a route default ('sales-ledger' or
 * 'purchase-ledger') and authorisation is route middleware.
 *
 * The screen pages by bill; the Excel and CSV files list every bill. The PDF
 * lists whole bills up to PDF_LINE_CAP item lines (Dompdf's memory and time
 * grow with every table row) and says so; its totals are still those of the
 * full filtered set.
 */
class BillItemLedgerController extends Controller
{
    /**
     * Counted in item lines: what Dompdf lays out within a 128 MB memory
     * limit. The CSV and Excel files have no cap. Read through `static::` so
     * a test can bind a subclass with a smaller cap.
     */
    public const PDF_LINE_CAP = 250;

    private const PER_PAGE_OPTIONS = [20, 40, 80, 100];

    private const PAYMENT_MODES = ['cash', 'bank', 'partial', 'credit'];

    public function index(Request $request, string $ledger): Response
    {
        $branchFilter = BranchFilter::fromRequest($request);
        $filters = $this->filters($request, $ledger, $branchFilter);
        $report = $this->report($ledger, $filters, $branchFilter);

        return Inertia::render($ledger === BillItemLedger::PURCHASE ? 'Tenant/Reports/PurchaseLedger' : 'Tenant/Reports/SalesLedger', [
            'bills' => $report->paginate($filters['perPage']),
            'totals' => $report->totals(),
            'parties' => BillItemLedger::partyModel($ledger)::query()->orderBy('name')->get(['id', 'name']),
            'stores' => BranchStock::storeOptions($branchFilter, Store::where('is_active', true))->orderBy('name')->get(['id', 'name']),
            ...$filters,
            'branchReport' => $branchFilter->payload(),
        ]);
    }

    public function export(Request $request, string $ledger): BinaryFileResponse
    {
        [$export, $name] = $this->spreadsheet($request, $ledger);

        return Excel::download($export, "{$name}.xlsx");
    }

    public function csv(Request $request, string $ledger): StreamedResponse
    {
        [$export, $name] = $this->spreadsheet($request, $ledger);

        return response()->streamDownload(function () use ($export): void {
            $handle = fopen('php://output', 'w');
            $export->writeCsv($handle);
            fclose($handle);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function pdf(Request $request, string $ledger): HttpResponse
    {
        $branchFilter = BranchFilter::fromRequest($request);
        $filters = $this->filters($request, $ledger, $branchFilter);
        $report = $this->report($ledger, $filters, $branchFilter);
        $totals = $report->totals();
        $title = $ledger === BillItemLedger::PURCHASE ? 'Purchase Ledger' : 'Sales Ledger';
        $today = Carbon::today()->toDateString();

        $pdf = Pdf::loadView('pdf.bill-item-ledger', [
            'company' => CompanySetting::current(),
            'documentNumber' => "{$title} {$filters['from']} to {$filters['to']}",
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'ledger' => $ledger,
            'title' => $title,
            'bills' => $report->billsWithinLineCap(static::PDF_LINE_CAP),
            'totals' => $totals,
            'count' => $totals['count'],
            'from' => $filters['from'],
            'to' => $filters['to'],
            'branchFilterLabel' => $branchFilter->isActive() ? $branchFilter->label() : null,
            'withBranch' => $branchFilter->isActive(),
            'filterLabels' => $this->filterLabels($ledger, $filters),
        ]);

        return $pdf->stream("{$ledger}-{$filters['from']}-to-{$filters['to']}.pdf");
    }

    /**
     * The full filtered set, never capped, and its file name without extension.
     *
     * @return array{0: BillItemLedgerExport, 1: string}
     */
    private function spreadsheet(Request $request, string $ledger): array
    {
        $branchFilter = BranchFilter::fromRequest($request);
        $filters = $this->filters($request, $ledger, $branchFilter);
        $report = $this->report($ledger, $filters, $branchFilter);

        return [
            new BillItemLedgerExport(
                $ledger,
                $report->bills(),
                $report->totals(),
                $filters['from'],
                $filters['to'],
                $branchFilter->isActive(),
                $branchFilter->isActive() ? $branchFilter->label() : null,
                $this->filterLabels($ledger, $filters),
            ),
            "{$ledger}-{$filters['from']}-to-{$filters['to']}",
        ];
    }

    /**
     * @param  array{from: string, to: string, partyId: int|null, storeId: int|null, paymentMode: string|null, perPage: int}  $filters
     */
    private function report(string $ledger, array $filters, BranchFilter $branchFilter): BillItemLedger
    {
        return new BillItemLedger(
            $ledger,
            $filters['from'],
            $filters['to'],
            $filters['partyId'],
            $filters['storeId'],
            $filters['paymentMode'],
            $branchFilter,
        );
    }

    /**
     * Strict input: a malformed date, a half-supplied or reversed range, an
     * unknown party, store, payment mode or page size is an error the page
     * shows, never a silent fallback to other figures. The browser is sent to
     * the ledger without filters: going back would repeat a URL that has
     * itself become invalid (say, its customer was deleted) forever.
     *
     * @return array{from: string, to: string, partyId: int|null, storeId: int|null, paymentMode: string|null, perPage: int}
     */
    private function filters(Request $request, string $ledger, BranchFilter $branchFilter): array
    {
        $isPurchase = $ledger === BillItemLedger::PURCHASE;
        $partyKey = $isPurchase ? 'supplier_id' : 'customer_id';

        $validator = Validator::make($request->all(), [
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            $partyKey => ['nullable', 'integer', $isPurchase ? 'exists:suppliers,id' : 'exists:customers,id'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'payment_mode' => ['nullable', 'string', Rule::in(self::PAYMENT_MODES)],
            'per_page' => ['nullable', 'integer', Rule::in(self::PER_PAGE_OPTIONS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route("tenant.reports.{$ledger}"));
        }

        [$from, $to] = $this->resolveDateRange($request);

        return [
            'from' => $from,
            'to' => $to,
            'partyId' => $request->integer($partyKey) ?: null,
            'storeId' => $branchFilter->allowedStoreId($request->integer('store_id') ?: null),
            'paymentMode' => $request->string('payment_mode')->toString() ?: null,
            'perPage' => $request->integer('per_page') ?: self::PER_PAGE_OPTIONS[0],
        ];
    }

    /**
     * The validated range, else the open fiscal year, else month to date.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(Request $request): array
    {
        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();

        if ($from !== '' && $to !== '') {
            return [$from, $to];
        }

        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

        if ($fiscalYear) {
            return [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString()];
        }

        return [now()->startOfMonth()->toDateString(), now()->toDateString()];
    }

    /**
     * The applied filters in words, so a filtered file never reads as
     * company totals.
     *
     * @param  array{partyId: int|null, storeId: int|null, paymentMode: string|null, ...}  $filters
     * @return list<string>
     */
    private function filterLabels(string $ledger, array $filters): array
    {
        $labels = [];

        if ($filters['partyId'] !== null) {
            $labels[] = ($ledger === BillItemLedger::PURCHASE ? 'Supplier: ' : 'Customer: ')
                .BillItemLedger::partyModel($ledger)::query()->whereKey($filters['partyId'])->value('name');
        }

        if ($filters['storeId'] !== null) {
            $labels[] = 'Store: '.Store::query()->whereKey($filters['storeId'])->value('name');
        }

        if ($filters['paymentMode'] !== null) {
            $labels[] = 'Payment mode: '.ucfirst($filters['paymentMode']);
        }

        return $labels;
    }
}
