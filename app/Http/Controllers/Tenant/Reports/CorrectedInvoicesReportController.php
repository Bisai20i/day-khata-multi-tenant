<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Exports\CorrectedInvoicesExport;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchListFilter;
use App\Support\NepaliCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Invoices that were corrected or cancelled by credit note (IRD 6(ja)/6(ta),
 * IRD Phase 3 T-B4). In e-billing mode a printed invoice is never edited or
 * cancelled in place: a posted credit note (SalesReturn.credit_note_kind =
 * 'correction' or 'cancellation') offsets it and, for a correction, a new Sale
 * whose replaces_sale_id points back at it takes its place. The original stays
 * status 'posted', so the Cancelled Documents report never lists it - this
 * report does.
 *
 * One row per posted credit note, newest credit note first. The page, the PDF
 * and the Excel export share one query and one row shape; only the PDF is
 * capped.
 */
class CorrectedInvoicesReportController extends Controller
{
    /**
     * The PDF prints at most this many of the newest rows; the Excel export is
     * the unbounded one.
     */
    private const PDF_ROW_CAP = 1000;

    private const KINDS = ['correction', 'cancellation'];

    public function index(Request $request): Response
    {
        [$from, $to, $kind] = $this->filters($request);

        return Inertia::render('Tenant/Reports/CorrectedInvoices', [
            'rows' => $this->rowsFor($this->query($request, $from, $to, $kind)->get(), $request),
            'from' => $from,
            'to' => $to,
            'kind' => $kind,
        ]);
    }

    public function export(Request $request)
    {
        [$from, $to, $kind] = $this->filters($request);

        return Excel::download(
            new CorrectedInvoicesExport(
                $this->rowsFor($this->query($request, $from, $to, $kind)->get(), $request),
                BranchListFilter::columnVisible($request),
            ),
            'corrected-invoices.xlsx',
        );
    }

    public function pdf(Request $request)
    {
        [$from, $to, $kind] = $this->filters($request);

        $query = $this->query($request, $from, $to, $kind);
        $total = (clone $query)->reorder()->count();
        $notes = $query->limit(self::PDF_ROW_CAP)->get();

        $today = now()->toDateString();

        $pdf = Pdf::loadView('pdf.corrected-invoices', [
            'company' => CompanySetting::current(),
            'documentNumber' => 'Corrected / Credit-Noted Invoices',
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'from' => $from,
            'to' => $to,
            'kind' => $kind,
            'rows' => $this->rowsFor($notes, $request),
            'total' => $total,
            'showBranch' => BranchListFilter::columnVisible($request),
        ]);

        // The layout's @page size wins over this in Dompdf, so the view also
        // declares landscape itself.
        $pdf->setPaper('a4', 'landscape');

        return $pdf->stream('corrected-invoices.pdf');
    }

    /**
     * The applied filters. An unset, malformed or unknown value is "no
     * filter" (null) rather than an error, like the cancelled report.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function filters(Request $request): array
    {
        $kind = $request->string('kind')->toString();

        return [
            $this->dateOrNull($request->string('from')->toString()),
            $this->dateOrNull($request->string('to')->toString()),
            in_array($kind, self::KINDS, true) ? $kind : null,
        ];
    }

    private function dateOrNull(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    /**
     * Posted, kind-stamped credit notes of the switcher's branch, filtered by
     * the credit note's own date, newest first. A credit note with no parent
     * sale (an unlinked return) never carries a kind, but is excluded
     * explicitly so a row always has an original invoice to name.
     *
     * @return Builder<SalesReturn>
     */
    private function query(Request $request, ?string $from, ?string $to, ?string $kind): Builder
    {
        $query = SalesReturn::query()
            ->whereNotNull('credit_note_kind')
            ->where('status', 'posted')
            ->whereNotNull('sale_id')
            ->when($kind !== null, fn (Builder $q) => $q->where('credit_note_kind', $kind))
            ->when($from !== null, fn (Builder $q) => $q->whereDate('date', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->whereDate('date', '<=', $to))
            ->with('creator:id,name')
            ->when(BranchListFilter::columnVisible($request), fn (Builder $q) => $q->with('branch:id,name'))
            ->orderByDesc('date')
            ->orderByDesc('id');

        return BranchListFilter::apply($query, $request);
    }

    /**
     * @param  Collection<int, SalesReturn>  $notes
     * @return array<int, array{original_id: int, original_invoice: string, original_date: string, buyer: ?string, original_total: string, kind: string, credit_note_number: string, credit_note_date: string, credit_note_total: string, reason: ?string, done_by: ?string, done_at: ?string, replacement_invoice: ?string, replacement_date: ?string, replacement_total: ?string, branch?: ?array{id: int, name: string}}>
     */
    private function rowsFor(Collection $notes, Request $request): array
    {
        if ($notes->isEmpty()) {
            return [];
        }

        $showBranch = BranchListFilter::columnVisible($request);
        $saleIds = $notes->pluck('sale_id')->unique()->values()->all();

        // The numbers of the documents a credit note points at are read
        // outside the branch scope: the credit note itself was already
        // narrowed, and an invoice number is not branch-private.
        [$originals, $replacements] = BranchContext::unrestricted(function () use ($saleIds): array {
            $originals = Sale::query()
                ->with('customer:id,name')
                ->whereIn('id', $saleIds)
                ->get(['id', 'customer_id', 'invoice_number', 'date', 'total', 'buyer_name'])
                ->keyBy('id');

            // A correction normally has one replacement; if it was itself
            // replaced or cancelled later, the latest live one wins, else the
            // latest of all.
            $replacements = [];
            Sale::query()
                ->whereIn('replaces_sale_id', $saleIds)
                ->orderBy('id')
                ->get(['id', 'replaces_sale_id', 'invoice_number', 'date', 'total', 'status'])
                ->each(function (Sale $sale) use (&$replacements): void {
                    $key = (int) $sale->getAttribute('replaces_sale_id');

                    if (! isset($replacements[$key]) || $sale->status !== 'cancelled') {
                        $replacements[$key] = $sale;
                    }
                });

            return [$originals, $replacements];
        });

        return $notes
            ->map(function (SalesReturn $note) use ($originals, $replacements, $showBranch): ?array {
                /** @var ?Sale $original */
                $original = $originals->get($note->sale_id);

                if ($original === null) {
                    return null;
                }

                $kind = (string) $note->getAttribute('credit_note_kind');
                $replacement = $kind === 'correction' ? ($replacements[(int) $note->sale_id] ?? null) : null;

                $row = [
                    'original_id' => (int) $original->id,
                    'original_invoice' => $original->invoice_number ?? "#{$original->id}",
                    'original_date' => $original->date->toDateString(),
                    'buyer' => $original->buyer_name ?: $original->customer?->name,
                    'original_total' => (string) $original->total,
                    'kind' => $kind,
                    'credit_note_number' => $note->documentNumber(),
                    'credit_note_date' => $note->date->toDateString(),
                    'credit_note_total' => (string) $note->total,
                    'reason' => $note->reason,
                    'done_by' => $note->creator?->name,
                    'done_at' => $note->created_at?->format('Y-m-d H:i'),
                    'replacement_invoice' => $replacement === null ? null : ($replacement->invoice_number ?? "#{$replacement->id}"),
                    'replacement_date' => $replacement?->date->toDateString(),
                    'replacement_total' => $replacement === null ? null : (string) $replacement->total,
                ];

                if ($showBranch) {
                    $row['branch'] = $note->branch === null
                        ? null
                        : ['id' => (int) $note->branch->id, 'name' => $note->branch->name];
                }

                return $row;
            })
            ->filter()
            ->values()
            ->all();
    }
}
