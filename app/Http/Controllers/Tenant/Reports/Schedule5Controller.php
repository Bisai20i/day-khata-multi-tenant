<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Exports\Schedule5Export;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\MasterBill;
use App\Support\NepaliCalendar;
use App\Support\Reports\Schedule5Report;
use App\Support\Reports\Schedule5Xml;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The IRD Schedule 5 "master bill" report (rule 6(ङ), ird.md T-F1): every
 * issued invoice and credit note with its print, sync and active state, as
 * a page and as Excel, PDF and XML downloads.
 *
 * Every action goes through Schedule5Report::build() with the same validated
 * filters, so the four outputs can never disagree. Rows are never paginated
 * or dropped on the page, Excel or XML: cancelled and replaced bills stay
 * listed, flagged inactive (rule 6(ज)), exactly as the sibling VAT books pass
 * every row to the page. Only the PDF lists at most PDF_ROW_CAP rows
 * (Dompdf's memory and time grow with every table row); its totals are still
 * those of the full set and the sheet points at the Excel/XML downloads.
 *
 * Authorisation is route middleware (`can:tax_reports.view`, plus
 * `can:tax_reports.export` on the downloads); branch visibility is
 * MasterBill's own access scope.
 */
class Schedule5Controller extends Controller
{
    /**
     * Same cap as the Print Log, Activity Log and Cancelled Documents PDFs.
     * Read through `static::` so a test can bind a subclass with a smaller cap.
     */
    public const PDF_ROW_CAP = 1000;

    public function __construct(private readonly Schedule5Report $schedule5) {}

    public function index(Request $request): Response
    {
        $report = $this->schedule5->build($this->filters($request));

        return Inertia::render('Tenant/Reports/Schedule5', [
            'report' => $report,
            'filters' => $report['filters'],
            'fiscalYears' => FiscalYear::query()->orderByDesc('start_date')->get(['id', 'name', 'status']),
            'documentTypeOptions' => [
                ['value' => MasterBill::DOCUMENT_INVOICE, 'label' => 'Invoice'],
                ['value' => MasterBill::DOCUMENT_CREDIT_NOTE, 'label' => 'Credit note'],
            ],
        ]);
    }

    /**
     * Same rows and totals as index(), as a real .xlsx.
     */
    public function export(Request $request)
    {
        $report = $this->schedule5->build($this->filters($request));

        if ($report['filters']['fiscal_year_id'] !== null) {
            $report['filters']['fiscal_year_label'] = FiscalYear::query()->whereKey($report['filters']['fiscal_year_id'])->value('name');
        }

        return Excel::download(
            new Schedule5Export($report),
            $this->fileName($report, 'xlsx'),
        );
    }

    public function pdf(Request $request)
    {
        $report = $this->schedule5->build($this->filters($request));
        $filters = $report['filters'];
        $generatedAt = Carbon::now();
        $today = $generatedAt->toDateString();
        $title = 'Schedule 5 - Master Bill';

        $pdf = Pdf::loadView('pdf.schedule5', [
            // Only the listed rows are capped; `totals` were summed over every row by build().
            'report' => ['rows' => array_slice($report['rows'], 0, static::PDF_ROW_CAP)] + $report,
            'rowCount' => count($report['rows']),
            'filters' => $filters,
            'company' => CompanySetting::current(),
            'generatedAt' => $generatedAt,
            'title' => $title,
            'documentNumber' => "{$title} - {$filters['from']} to {$filters['to']}",
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'fiscalYearName' => $filters['fiscal_year_id'] === null
                ? ''
                : (FiscalYear::query()->whereKey($filters['fiscal_year_id'])->value('name') ?? ''),
        ])->setPaper('a4', 'landscape');

        return $pdf->stream($this->fileName($report, 'pdf'));
    }

    /**
     * The IRD XML layout. Resolved through the container so the renderer may
     * be written as either a static or an instance method.
     */
    public function xml(Request $request)
    {
        $report = $this->schedule5->build($this->filters($request));

        $xml = app(Schedule5Xml::class)->render($report, $report['filters'], CompanySetting::current());

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->fileName($report, 'xml').'"',
        ]);
    }

    /**
     * Strict, as every other report: a malformed, reversed or half-supplied
     * range, an unknown fiscal year or an unknown option is a 422 the page
     * shows, never a silent fallback, so a download name can only ever carry
     * two clean Y-m-d dates. The default period (when no range is given) is
     * resolved by Schedule5Report.
     *
     * @return array{from: string|null, to: string|null, fiscal_year_id: int|null, document_type: string|null, status: string|null, sync: string|null, search: string}
     */
    private function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:2200-12-31'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'document_type' => ['nullable', 'string', Rule::in(Schedule5Report::DOCUMENT_TYPES)],
            'status' => ['nullable', 'string', Rule::in(Schedule5Report::STATUSES)],
            'sync' => ['nullable', 'string', Rule::in(Schedule5Report::SYNC_STATES)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();
        $documentType = $request->string('document_type')->toString();
        $status = $request->string('status')->toString();
        $sync = $request->string('sync')->toString();

        return [
            'from' => $from !== '' ? $from : null,
            'to' => $to !== '' ? $to : null,
            'fiscal_year_id' => $request->integer('fiscal_year_id') ?: null,
            'document_type' => $documentType !== '' ? $documentType : null,
            'status' => $status !== '' ? $status : null,
            'sync' => $sync !== '' ? $sync : null,
            'search' => $request->string('search')->trim()->toString(),
        ];
    }

    /**
     * "schedule5-2025-07-17-2026-07-16.xlsx": the resolved period, never raw
     * input, so the header can only carry validated Y-m-d dates.
     *
     * @param  array{filters: array{from: string, to: string}}  $report
     */
    private function fileName(array $report, string $extension): string
    {
        return "schedule5-{$report['filters']['from']}-{$report['filters']['to']}.{$extension}";
    }
}
