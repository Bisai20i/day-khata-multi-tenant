<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Exports\PrintLogExport;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\PrintLog;
use App\Support\Branches\BranchMorphVisibility;
use App\Support\NepaliCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Read-only view over the `print_logs` rows written by `PrintLog::record()`
 * (contract C9). Admin-only, per routes/tenant-reports-print-log.php.
 *
 * The audit point of this report is reprints: a document printed once is
 * routine, the same invoice printed a fourth time by a fourth user is the
 * thing an owner or an auditor wants to see. So the default ordering is
 * newest first and the copy number is a first-class column.
 *
 * Excel and PDF downloads (ird.md T-D3) use the same filters plus an
 * `order` option (`desc`, the default, or `asc` for a chronological audit
 * read). They are gated by the existing `activity_log.export` permission on
 * top of the route group's `print_log.view`, checked here as well so the
 * gate holds however the route is wired.
 */
class PrintLogReportController extends Controller
{
    /**
     * Column names that hold a document's own printed number, most specific
     * first. Read through `getAttribute()` so a column a sibling module has
     * not migrated in yet simply reads as null instead of erroring - see
     * contract C7, where `invoice_number`, `credit_note_number` and
     * `debit_note_number` are added by T04, T05 and T06.
     *
     * @var list<string>
     */
    private const NUMBER_ATTRIBUTES = [
        'invoice_number',
        'credit_note_number',
        'debit_note_number',
        'bill_number',
        'reference_number',
    ];

    /**
     * The PDF lists at most this many rows (same cap as the Activity Log and
     * Cancelled Documents PDFs); the Excel download is the unbounded one.
     */
    private const PDF_ROW_CAP = 1000;

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        $logs = $this->filteredQuery($filters)
            ->paginate(50)
            ->withQueryString()
            ->through(fn (PrintLog $log): array => $this->row($log));

        return Inertia::render('Tenant/Reports/PrintLog', [
            'logs' => $logs,
            'documentTypes' => $this->documentTypeOptions(),
            'filters' => $filters,
        ]);
    }

    /**
     * Every matching print-log row as an .xlsx, in the requested order.
     */
    public function export(Request $request): BinaryFileResponse
    {
        abort_unless($request->user()?->can('activity_log.export'), 403);

        $filters = $this->filters($request);

        return Excel::download(
            new PrintLogExport($this->filteredQuery($filters), fn (PrintLog $log): array => $this->row($log)),
            'print-log.xlsx',
        );
    }

    /**
     * Printable copy of the print log, in the requested order. Capped at
     * PDF_ROW_CAP rows: with `desc` the cap keeps the newest prints, with
     * `asc` the oldest; the sheet says which and points at the Excel export.
     */
    public function pdf(Request $request): HttpResponse
    {
        abort_unless($request->user()?->can('activity_log.export'), 403);

        $filters = $this->filters($request);
        $query = $this->filteredQuery($filters);

        $total = (clone $query)->count();
        $rows = $query->limit(self::PDF_ROW_CAP)->get()
            ->map(fn (PrintLog $log): array => $this->row($log))
            ->all();

        $today = now()->toDateString();

        $pdf = Pdf::loadView('pdf.print-log', [
            'company' => CompanySetting::current(),
            'documentNumber' => 'Print Log',
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'from' => $filters['from'],
            'to' => $filters['to'],
            'fromBs' => $filters['from'] !== null ? NepaliCalendar::formatBs($filters['from']) : '',
            'toBs' => $filters['to'] !== null ? NepaliCalendar::formatBs($filters['to']) : '',
            'documentTypeLabel' => $filters['printable_type'] !== null ? $this->documentTypeLabel($filters['printable_type']) : null,
            'copiesOnly' => $filters['copies_only'],
            'order' => $filters['order'],
            'rows' => $rows,
            'total' => $total,
        ]);

        return $pdf->stream('print-log.pdf');
    }

    /**
     * The page's filters, read once so the page and both downloads agree.
     * `order` is `desc` (newest first, the default) unless `asc` is asked
     * for; any other value falls back to `desc`.
     *
     * Strict, as Schedule5Controller::filters() and the other reports: a
     * malformed or reversed date, or a document type that cannot be a model
     * class name, is a 422 the page shows (a redirect back with session
     * errors for a browser visit), never a silently ignored filter or a
     * whereDate() on garbage. Either date may be given alone - an open-ended
     * range is a legitimate audit question here ("every print since...").
     * The document type is not pinned to a list: the types offered are read
     * from the log itself (documentTypeOptions()), so an unknown but well-
     * formed class simply matches nothing.
     *
     * @return array{from: ?string, to: ?string, printable_type: ?string, copies_only: bool, order: 'asc'|'desc'}
     */
    private function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:2200-12-31'],
            'printable_type' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/'],
        ]);

        return [
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
            'printable_type' => $request->string('printable_type')->toString() ?: null,
            'copies_only' => $request->boolean('copies_only'),
            'order' => $request->string('order')->toString() === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * print_logs has no branch column: a branch-restricted user must not see
     * who printed another branch's documents, and when. A no-op for the
     * owner and all-branch users (plan 12, section 5.7). The id is the
     * tie-break in the same direction, so two prints in the same second keep
     * a stable order.
     *
     * @param  array{from: ?string, to: ?string, printable_type: ?string, copies_only: bool, order: 'asc'|'desc'}  $filters
     * @return Builder<PrintLog>
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = PrintLog::query();

        BranchMorphVisibility::apply($query, 'printable_type', 'printable_id');

        return $query
            ->with(['printable', 'printedBy:id,name'])
            ->when($filters['printable_type'], fn ($query) => $query->where('printable_type', $filters['printable_type']))
            ->when($filters['from'], fn ($query) => $query->whereDate('printed_at', '>=', $filters['from']))
            ->when($filters['to'], fn ($query) => $query->whereDate('printed_at', '<=', $filters['to']))
            ->when($filters['copies_only'], fn ($query) => $query->where('copy_number', '>', 1))
            ->orderBy('printed_at', $filters['order'])
            ->orderBy('id', $filters['order']);
    }

    /**
     * One listed row, shared by the page, the Excel sheet and the PDF.
     *
     * @return array{id: int, document_type: string, document_number: string, copy_number: int, is_copy: bool, printed_by: ?string, printed_at_ad: ?string, printed_at_bs: string, method: ?string}
     */
    private function row(PrintLog $log): array
    {
        return [
            'id' => $log->id,
            'document_type' => $this->documentTypeLabel($log->printable_type),
            'document_number' => $this->documentNumber($log),
            'copy_number' => $log->copy_number,
            'is_copy' => $log->copy_number > 1,
            'printed_by' => $log->printedBy?->name,
            'printed_at_ad' => $log->printed_at?->format('Y-m-d H:i'),
            'printed_at_bs' => NepaliCalendar::formatBs($log->printed_at?->toDateString()),
            'method' => $log->method,
        ];
    }

    /**
     * The document types that actually appear in this tenant's log, read
     * from the table itself rather than from a hand-kept list of models.
     * Modules are being added in parallel, so a list maintained here would
     * be out of date the week it was written.
     *
     * A branch-restricted user is only offered the types of rows they can
     * see, through the same filter as the list itself.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function documentTypeOptions(): array
    {
        return BranchMorphVisibility::apply(PrintLog::query(), 'printable_type', 'printable_id')
            ->select('printable_type')
            ->distinct()
            ->orderBy('printable_type')
            ->pluck('printable_type')
            ->map(fn (string $type) => ['value' => $type, 'label' => $this->documentTypeLabel($type)])
            ->values()
            ->all();
    }

    /**
     * "App\Models\SalesReturn" reads as "Sales Return".
     */
    private function documentTypeLabel(string $printableType): string
    {
        $basename = str_contains($printableType, '\\')
            ? substr($printableType, strrpos($printableType, '\\') + 1)
            : $printableType;

        return trim(preg_replace('/(?<!^)([A-Z])/', ' $1', $basename) ?? $basename);
    }

    /**
     * The number printed on the document itself, falling back to "#{id}" for
     * a document type that has no stored number (and for rows whose document
     * has since been deleted, where `printable` resolves to null).
     */
    private function documentNumber(PrintLog $log): string
    {
        $document = $log->printable;

        if (! $document instanceof Model) {
            return '#'.$log->printable_id;
        }

        foreach (self::NUMBER_ATTRIBUTES as $attribute) {
            $value = $document->getAttribute($attribute);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '#'.$document->getKey();
    }
}
