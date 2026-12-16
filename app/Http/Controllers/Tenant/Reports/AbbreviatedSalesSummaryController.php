<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Exports\AbbreviatedSalesSummaryExport;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\Sale;
use App\Models\Store;
use App\Support\Branches\BranchFilter;
use App\Support\Branches\BranchStock;
use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Day-wise summary of abbreviated tax invoices (ABIT bills): one row per day
 * with its bill number range, counts and VAT figures, as a page, Excel and PDF.
 *
 * The figures are the Sales VAT Book's own abbreviated rows added up by date,
 * so the two always reconcile: a bill counts on its issue date (also when it
 * was cancelled later), a cancellation comes back out as a negative on the
 * date it was cancelled, an edited bill shows its current figures, and sales
 * returns / credit notes are not deducted.
 *
 * In a fiscal year numbered per branch each branch has its own bill series,
 * so a day gets one row per series and a number range never spans two.
 *
 * Authorisation is route middleware (`can:tax_reports.view`, plus
 * `can:tax_reports.export` on the downloads).
 */
class AbbreviatedSalesSummaryController extends Controller
{
    /**
     * Same cap as the tax book PDFs.
     */
    public const PDF_ROW_CAP = 1000;

    private const MONEY_KEYS = ['nontaxable_amount', 'taxable_amount', 'vat_amount', 'round_off', 'total'];

    public function __construct(private readonly SalesPurchaseReportController $reports) {}

    public function index(Request $request): Response
    {
        [$from, $to, $storeId, $branchFilter] = $this->filters($request);

        return Inertia::render('Tenant/Reports/AbbreviatedSalesSummary', [
            ...$this->payload($from, $to, $storeId, $branchFilter),
            'from' => $from,
            'to' => $to,
            'storeId' => $storeId,
            'stores' => BranchStock::storeOptions($branchFilter, Store::where('is_active', true))->orderBy('name')->get(['id', 'name']),
            'branchReport' => $branchFilter->payload(),
        ]);
    }

    public function export(Request $request)
    {
        [$from, $to, $storeId, $branchFilter] = $this->filters($request);
        $data = $this->payload($from, $to, $storeId, $branchFilter);

        return Excel::download(
            new AbbreviatedSalesSummaryExport($data['rows'], $data['totals'], $this->hasBranchColumn($data['rows']), $branchFilter->isActive() ? $branchFilter->label() : null, $from, $to),
            "abbreviated-sales-summary-{$from}-to-{$to}.xlsx",
        );
    }

    public function pdf(Request $request)
    {
        [$from, $to, $storeId, $branchFilter] = $this->filters($request);
        $data = $this->payload($from, $to, $storeId, $branchFilter);
        $today = Carbon::today()->toDateString();

        $pdf = Pdf::loadView('pdf.abbreviated-sales-summary', [
            'company' => CompanySetting::current(),
            'documentNumber' => "Abbreviated Invoice Day Summary {$from} to {$to}",
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'branchFilterLabel' => $branchFilter->isActive() ? $branchFilter->label() : null,
            'withBranch' => $this->hasBranchColumn($data['rows']),
            'from' => $from,
            'to' => $to,
            'rows' => $data['rows']->take(static::PDF_ROW_CAP)->all(),
            'totals' => $data['totals'],
            'count' => $data['rows']->count(),
        ]);

        return $pdf->stream("abbreviated-sales-summary-{$from}-to-{$to}.pdf");
    }

    /**
     * @return array{rows: Collection<int, array<string, mixed>>, totals: array<string, string|int>}
     */
    private function payload(string $from, string $to, ?int $storeId, BranchFilter $branchFilter): array
    {
        $bills = $this->reports->salesVatBookPayload($from, $to, $storeId, $branchFilter, 'abbreviated')['rows'];

        $seriesBranches = $this->seriesBranchesBySale($bills->pluck('id'));
        // Read from the table, not the branch filter: the series split must stay
        // labelled after the company is back to a single active branch.
        $branchNames = $seriesBranches->isEmpty() ? collect() : Branch::query()->pluck('name', 'id');

        $rows = $bills
            ->groupBy(fn (array $bill): string => $bill['date'].'|'.($seriesBranches[$bill['id']] ?? 0))
            ->map(fn (Collection $day, string $key): array => $this->dayRow($day, $key, $branchNames))
            ->sortBy([['date', 'asc'], ['series_branch_id', 'asc']])
            ->values();

        $totals = [
            'bill_count' => (int) $rows->sum('bill_count'),
            'cancelled_count' => (int) $rows->sum('cancelled_count'),
        ];

        foreach (self::MONEY_KEYS as $key) {
            $totals[$key] = $this->sum($rows, $key);
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Sale id => branch whose own series numbered it, for those of the given
     * bills that sit in a per-branch numbered fiscal year. A bill absent here
     * belongs to the company's shared series.
     *
     * The ids are inlined as integers, not bound, so a long range cannot run
     * into the database's bound parameter limit.
     *
     * @param  Collection<int, int>  $saleIds
     * @return Collection<int, int>
     */
    private function seriesBranchesBySale(Collection $saleIds): Collection
    {
        $years = FiscalYear::query()->where('numbering_scope', FiscalYear::NUMBERING_PER_BRANCH)->pluck('id');

        if ($years->isEmpty()) {
            return collect();
        }

        return Sale::query()
            ->whereIntegerInRaw('id', $saleIds)
            ->whereIn('fiscal_year_id', $years)
            ->pluck('branch_id', 'id');
    }

    /**
     * One day of one bill series. First and last are taken over the bills
     * issued that day, ordered by their trailing sequence number (ABIT-9
     * comes before ABIT-10); both are null on a day with only cancellations.
     *
     * @param  Collection<int, array<string, mixed>>  $day
     * @param  Collection<int, string>  $branchNames  Branch id => name.
     * @return array<string, mixed>
     */
    private function dayRow(Collection $day, string $key, Collection $branchNames): array
    {
        [$date, $seriesBranchId] = explode('|', $key);
        $issued = $day->where('entry', 'issued');
        $numbers = $issued->pluck('invoice_number')
            ->filter()
            ->sortBy(fn (string $number): int => preg_match('/\d+$/', $number, $digits) === 1 ? (int) $digits[0] : 0)
            ->values();

        $row = [
            'date' => $date,
            'series_branch_id' => (int) $seriesBranchId,
            'first_number' => $numbers->first(),
            'last_number' => $numbers->last(),
            'bill_count' => $issued->count(),
            'cancelled_count' => $day->where('entry', 'cancelled')->count(),
        ];

        foreach (self::MONEY_KEYS as $moneyKey) {
            $row[$moneyKey] = $this->sum($day, $moneyKey);
        }

        if ((int) $seriesBranchId !== 0) {
            $row['branch'] = $branchNames->get((int) $seriesBranchId);
        }

        return $row;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function sum(Collection $rows, string $key): string
    {
        return Money::sum($rows->map(fn (array $row) => Money::of($row[$key])))->toString();
    }

    /**
     * Only rows split by a branch series name their branch.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function hasBranchColumn(Collection $rows): bool
    {
        return $rows->contains(fn (array $row): bool => isset($row['branch']));
    }

    /**
     * Strict, as the Sales VAT Book: a malformed or half-supplied range is a
     * 422. With no range, the open fiscal year (else the current month).
     *
     * @return array{0: string, 1: string, 2: int|null, 3: BranchFilter}
     */
    private function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ]);

        $storeId = $request->integer('store_id') ?: null;
        $branchFilter = BranchFilter::fromRequest($request);
        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();

        if ($from !== '' && $to !== '') {
            return [$from, $to, $storeId, $branchFilter];
        }

        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

        if ($fiscalYear) {
            return [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString(), $storeId, $branchFilter];
        }

        return [now()->startOfMonth()->toDateString(), now()->toDateString(), $storeId, $branchFilter];
    }
}
