<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Support\Branches\BranchFilter;
use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use App\Support\Reports\TaxBookFormat;
use App\Support\Reports\TaxBookXml;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * PDF and XML downloads of the sales and purchase VAT books and the credit
 * and debit note registers (ird.md #10, T-V1, T-E1, T-E2).
 *
 * Rows and totals come from SalesPurchaseReportController's own payload
 * builders, the same ones behind the screen and the Excel export, so every
 * format shows identical figures for the same filters. Authorisation is route
 * middleware, matching each book's existing export route.
 *
 * The PDF lists at most PDF_ROW_CAP rows (Dompdf's memory and time grow with
 * every table row); its totals and count are still those of the full
 * filtered book, and the sheet says so and points at the XML and Excel
 * downloads, which are never capped.
 */
class TaxBookDownloadController extends Controller
{
    /**
     * Same cap as the Print Log, Activity Log and Cancelled Documents PDFs.
     * Read through `static::` so a test can bind a subclass with a smaller cap.
     */
    public const PDF_ROW_CAP = 1000;

    public function __construct(private readonly SalesPurchaseReportController $reports) {}

    public function pdf(Request $request, string $book)
    {
        [$data, $branchFilter] = $this->payload($request, $book);
        $today = Carbon::today()->toDateString();
        $format = TaxBookFormat::for($book);

        $pdf = Pdf::loadView('pdf.tax-book', [
            'company' => CompanySetting::current(),
            'format' => $format,
            'documentNumber' => "{$format['title']} {$data['from']} to {$data['to']}",
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'branchFilterLabel' => $branchFilter->isActive() ? $branchFilter->label() : null,
            'withBranch' => $branchFilter->isActive(),
            'from' => $data['from'],
            'to' => $data['to'],
            'rows' => $data['rows']->take(static::PDF_ROW_CAP)->all(),
            'totals' => $this->completeTotals($book, $data['rows'], $data['totals']),
            'count' => $data['rows']->count(),
        ]);

        return $pdf->stream("{$book}-{$data['from']}-to-{$data['to']}.pdf");
    }

    public function xml(Request $request, string $book)
    {
        [$data, $branchFilter] = $this->payload($request, $book);

        $xml = TaxBookXml::render(
            $book,
            $data['rows'],
            $this->completeTotals($book, $data['rows'], $data['totals']),
            CompanySetting::current(),
            $data['from'],
            $data['to'],
            $branchFilter->isActive() ? $branchFilter->label() : null,
        );

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'."{$book}-{$data['from']}-to-{$data['to']}.xml".'"',
        ]);
    }

    /**
     * @return array{0: array{rows: Collection<int, array<string, mixed>>, totals: array<string, string|int>, from: string, to: string}, 1: BranchFilter}
     */
    private function payload(Request $request, string $book): array
    {
        abort_unless(in_array($book, TaxBookFormat::slugs(), true), 404);

        [$from, $to] = $this->resolveDateRange($request);
        $storeId = $request->integer('store_id') ?: null;
        $branchFilter = BranchFilter::fromRequest($request);

        $data = match ($book) {
            TaxBookFormat::SALES_VAT_BOOK => $this->reports->salesVatBookPayload($from, $to, $storeId, $branchFilter),
            TaxBookFormat::PURCHASE_VAT_BOOK => $this->reports->purchaseVatBookPayload($from, $to, $storeId, $branchFilter),
            TaxBookFormat::SALES_RETURN_REGISTER => $this->reports->salesReturnRegisterPayload($from, $to, $storeId, $branchFilter),
            TaxBookFormat::PURCHASE_RETURN_REGISTER => $this->reports->purchaseReturnRegisterPayload($from, $to, $storeId, $branchFilter),
        };

        return [$data, $branchFilter];
    }

    /**
     * A money column the payload does not total (the return registers carry a
     * TDS column but no TDS total) is summed here from the same rows with exact
     * decimals, so the footer never shows a silent zero.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals
     * @return array<string, string|int>
     */
    private function completeTotals(string $book, Collection $rows, array $totals): array
    {
        foreach (TaxBookFormat::for($book)['columns'] as $column) {
            if ($column['type'] !== 'money' || array_key_exists($column['key'], $totals)) {
                continue;
            }

            $sum = Money::zero();

            foreach ($rows as $row) {
                $sum = $sum->plus(Money::of($row[$column['key']] ?? '0'));
            }

            $totals[$column['key']] = $sum->toString();
        }

        return $totals;
    }

    /**
     * Strict, as the on-screen books: a malformed or half-supplied range is a
     * 422. With no range, the open fiscal year (else the current month).
     *
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ]);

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
}
