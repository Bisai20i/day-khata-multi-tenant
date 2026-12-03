<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Enums\FiscalYearStatus;
use App\Exports\Samples\OpeningStockSampleExport;
use App\Http\Controllers\Concerns\ImportsCsv;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\PrintLog;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchFormOptions;
use App\Support\Branches\BranchListFilter;
use App\Support\Branches\BranchRuleViolation;
use App\Support\Branches\BranchStoreOptions;
use App\Support\Money\Quantity;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockAdjustmentController extends Controller
{
    use ImportsCsv;

    /**
     * Columns of the opening-stock bulk-import template. item is matched by
     * exact name (case-insensitive) - a spreadsheet-friendly identifier, not
     * the internal id. Every row becomes one 'opening'-reason line
     * (direction forced to 'in', same as the manual create form) on a single
     * new StockAdjustment - see importOpeningStock()'s docblock for why
     * that's safe to build from only the rows that individually validate,
     * unlike a journal-voucher-based import that has to balance as a whole.
     *
     * @var list<string>
     */
    private const OPENING_STOCK_IMPORT_COLUMNS = ['item', 'quantity', 'unit_cost_rate', 'remarks'];

    /**
     * The list is bounded by a date range rather than loading every
     * adjustment a tenant has ever posted (audit P3, "stock adjustment
     * pagination"). It defaults to the open fiscal year, which is the window
     * anyone looking at this screen actually cares about; clearing both
     * dates falls back to the whole history.
     */
    public function index(Request $request): Response
    {
        $currentYear = FiscalYear::where('status', FiscalYearStatus::Open)->first();

        $from = $request->string('from')->toString() ?: $currentYear?->start_date?->toDateString();
        $to = $request->string('to')->toString() ?: $currentYear?->end_date?->toDateString();

        // Branches (plan 12, BR12): the list follows the top-bar switcher and
        // names each row's branch only when several branches can appear; the
        // create form offers a branch picker and only the stores of the
        // branches the user may use. A tenant that is not multi-branch gets
        // the same queries and payload as before.
        return Inertia::render('Tenant/Inventory/StockAdjustments/Index', [
            'stockAdjustments' => BranchListFilter::apply(StockAdjustment::query(), $request)
                // Opening-stock import batches have their own page and list
                // (openingStockIndex()); they are not stock adjustments here.
                ->where('is_opening_import', false)
                // lines.itemUnit (item 7): the alternate unit a line was
                // entered in, if any - the list shows the quantity as
                // entered, not silently in base units.
                ->with(['lines.item:id,name,unit', 'lines.itemUnit:id,name'])
                ->when(BranchListFilter::columnVisible($request), fn ($query) => $query->with('branch:id,name,code'))
                ->when($from !== null && $from !== '', fn ($query) => $query->whereDate('date', '>=', $from))
                ->when($to !== null && $to !== '', fn ($query) => $query->whereDate('date', '<=', $to))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get(),
            'filters' => ['from' => $from, 'to' => $to],
            // Alternate-unit entry (item 7): each item brings its own active
            // units so the create form can offer a picker, same shape
            // PurchaseController::index() already sends.
            'items' => Item::query()->where('is_stockable', true)->orderBy('name')
                ->with(['units' => fn ($q) => $q->where('is_active', true)->orderBy('name')])
                // inventory_class lets the form require a rate when a raw
                // material or finished good comes in (manufacturing MC8).
                ->get(['id', 'name', 'unit', 'inventory_class']),
            'stores' => BranchStoreOptions::apply(Store::where('is_active', true), $request)->orderBy('name')->get(),
            ...BranchFormOptions::props($request),
            // See PurchaseController::index()'s identical prop for the
            // rationale - the one closed year currently reopened for
            // correction, if any.
            'correctionFiscalYear' => FiscalYear::openForCorrection()?->only(['id', 'name', 'reopen_reason']),
        ]);
    }

    /**
     * Opening stock import page: its own list of imported opening batches,
     * separate from stock adjustments, with the import modal.
     */
    public function openingStockIndex(Request $request): Response
    {
        $currentYear = FiscalYear::where('status', FiscalYearStatus::Open)->first();

        $from = $request->string('from')->toString() ?: $currentYear?->start_date?->toDateString();
        $to = $request->string('to')->toString() ?: $currentYear?->end_date?->toDateString();

        return Inertia::render('Tenant/Inventory/OpeningStock/Index', [
            'openingBatches' => BranchListFilter::apply(StockAdjustment::query(), $request)
                ->where('is_opening_import', true)
                ->with(['lines.item:id,name,unit', 'lines.itemUnit:id,name'])
                ->when(BranchListFilter::columnVisible($request), fn ($query) => $query->with('branch:id,name,code'))
                ->when($from !== null && $from !== '', fn ($query) => $query->whereDate('date', '>=', $from))
                ->when($to !== null && $to !== '', fn ($query) => $query->whereDate('date', '<=', $to))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get(),
            'filters' => ['from' => $from, 'to' => $to],
            'stores' => BranchStoreOptions::apply(Store::where('is_active', true), $request)->orderBy('name')->get(),
            // Warns before a re-import, which replaces the existing batch
            // rather than adding to it (see importOpeningStock()). A batch
            // only replaces its own branch's (plan 12, BR08), so the warning
            // looks at the branch an import with no store lands in: the
            // user's posting branch. With only Main that is every batch,
            // exactly as before.
            'hasOpeningStockImport' => StockAdjustment::query()
                ->where('is_opening_import', true)
                ->where('status', 'posted')
                ->when(
                    $this->openingImportBranchId($request),
                    fn ($query, int $branchId) => $query->where('branch_id', $branchId),
                )
                ->exists(),
        ]);
    }

    /**
     * The branch an opening-stock import with no store named would land in
     * (StockAdjustment::postOpeningImport() places it like any adjustment).
     * Null when the user has no usable branch: the warning then falls back
     * to any batch at all, the pre-branch behaviour, and the import itself
     * is refused anyway.
     */
    private function openingImportBranchId(Request $request): ?int
    {
        try {
            return BranchContext::postingBranchId($request->user());
        } catch (BranchRuleViolation) {
            return null;
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            // Optional (plan 12, BR08): StockAdjustment::post() files the
            // adjustment in the store's branch and refuses a mismatch.
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'reason' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'exists:items,id'],
            // Null/omitted means the item's own base unit (item 7) - see
            // SaleController::store()'s identical rule for the rationale.
            // StockAdjustment::post()/resolveItemUnit() owns the cross-item
            // ownership check.
            'lines.*.item_unit_id' => ['nullable', 'integer', 'exists:item_units,id'],
            'lines.*.direction' => ['required', 'in:in,out'],
            'lines.*.reason_type' => ['required', 'in:damage,lost,correction,found,opening,other'],
            // `decimal:0,4` rejects an over-precise quantity here with a
            // clean field error instead of letting App\Casts\Decimal throw
            // further down. Audit P0-5: 0.00004 used to be charged for and
            // then stored as 0.0000.
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001', 'decimal:0,4'],
            'lines.*.unit_cost_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'lines.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $adjustment = StockAdjustment::post(
                Arr::except($data, ['lines']),
                $data['lines'],
                $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            // A refused branch belongs on the branch picker and a store
            // outside the branch on the store field; everything else stays
            // under `lines`, where it always was.
            return back()->withErrors([BranchFormOptions::errorField($e, 'lines', 'branch_id', 'store_id') => $e->getMessage()])->withInput();
        } catch (AuthorizationException $e) {
            return back()->withErrors(['reason' => $e->getMessage()])->withInput();
        }

        return $this->redirectToIndexShowing($adjustment)->with('status', 'Stock adjustment posted.');
    }

    /**
     * index() defaults to the open fiscal year's range, so an adjustment
     * dated outside it (back-dated, or in a correction year) would be
     * missing from the list it lands on. Pass the default range widened
     * just enough to include the row; an in-range one keeps the plain
     * redirect.
     */
    private function redirectToIndexShowing(StockAdjustment $adjustment): RedirectResponse
    {
        $routeName = $adjustment->is_opening_import ? 'tenant.opening-stock.index' : 'tenant.stock-adjustments.index';
        $currentYear = FiscalYear::where('status', FiscalYearStatus::Open)->first();
        $adjustmentDate = $adjustment->date->toDateString();
        $from = $currentYear?->start_date?->toDateString();
        $to = $currentYear?->end_date?->toDateString();

        if ($from === null || $to === null || $adjustmentDate < $from || $adjustmentDate > $to) {
            $query = ['from' => $from === null ? $adjustmentDate : min($from, $adjustmentDate), 'to' => $to === null ? $adjustmentDate : max($to, $adjustmentDate)];

            return redirect()->route($routeName, $query);
        }

        return redirect()->route($routeName);
    }

    public function cancel(Request $request, StockAdjustment $stock_adjustment): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $stock_adjustment->cancel($request->user(), $data['reason']);
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return $this->redirectToIndexShowing($stock_adjustment)->with('status', 'Stock adjustment cancelled.');
    }

    /**
     * Streams a printable PDF inline (not a forced download), so it opens in
     * a new browser tab from a plain anchor link on the Index page - same
     * pattern as SaleController::print()/PurchaseController::print(). A
     * stock adjustment has no invoice-style numbering sequence of its own
     * (see this class's docblock - it never touches the ledger), so the
     * document number is simply its own id, matching QuotationController::
     * print()'s fallback for a quotation with no reference_number.
     */
    public function print(Request $request, StockAdjustment $stock_adjustment): HttpResponse
    {
        $stock_adjustment->load(['store', 'lines.item', 'lines.itemUnit']);

        $pdf = Pdf::loadView('pdf.stock-adjustment', [
            'stockAdjustment' => $stock_adjustment,
            'company' => CompanySetting::current(),
            'documentNumber' => "ADJ-{$stock_adjustment->id}",
            'documentDate' => $stock_adjustment->date->format('Y-m-d'),
            // Records this print for the audit trail (CONTRACTS C9), same as
            // every other printable document - see QuotationController::
            // print() for the identical pattern.
            'copyNumber' => PrintLog::record($stock_adjustment, $request->user()),
        ]);

        return $pdf->stream("stock-adjustment-{$stock_adjustment->id}.pdf");
    }

    /**
     * Downloads a blank CSV template for the opening-stock bulk import, plus
     * one example row.
     */
    public function openingStockSampleExcel()
    {
        return Excel::download(new OpeningStockSampleExport, 'opening-stock-import-sample.xlsx');
    }

    public function openingStockTemplate(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, self::OPENING_STOCK_IMPORT_COLUMNS);
            fputcsv($handle, ['Bottled Water 1L', '100', '15.00', 'Opening stock as of setup']);
            fclose($handle);
        }, 'opening-stock-import-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Bulk sets each item's starting quantity via a single new
     * StockAdjustment - a variant of the exact same StockAdjustment::post()
     * used by the manual create form, not a parallel stock-movement
     * pathway, with every line forced to reason_type=opening (post() itself
     * also forces direction='in' regardless of what's passed, same
     * invariant as the manual form). Rows are matched by item name
     * (case-insensitive) since a spreadsheet operator can't reasonably be
     * expected to know internal item ids.
     *
     * The import is all-or-nothing (T7a): every row is validated first and,
     * if any row is invalid, nothing is written at all - no stock lines, no
     * journal, and the previous opening batch is left untouched - and every
     * bad row is reported back so the operator can fix the file and upload
     * it again. A partially imported opening stock would silently understate
     * the books, and the next re-import would replace it anyway.
     *
     * Once every row validates, the cancel of the previous batch, the new
     * stock lines and the opening journal all happen inside the single
     * DB::transaction of StockAdjustment::postOpeningImport(), so a failure
     * there (refused branch/store, closed year) rolls back to the state
     * before the upload too.
     *
     * Re-importing **replaces** the previous opening batch instead of
     * stacking a second set of opening quantities on top of it (audit P1),
     * and posts the one ledger entry opening stock gets - see
     * StockAdjustment::postOpeningImport() for both. The UI warns before the
     * upload so the replacement is never a surprise.
     */
    public function importOpeningStock(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
            'date' => ['required', 'date'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $rows = $this->parseCsvRows($request->file('file'));

        if ($rows === null || ! array_key_exists('item', $rows[0])) {
            return back()->withErrors(['file' => 'That file could not be read. Make sure it matches the downloaded template and has an "item" column.'])->withInput();
        }

        $items = Item::all(['id', 'name', 'is_stockable', 'inventory_class'])->keyBy(fn (Item $item) => strtolower($item->name));

        $seenItems = [];
        $skipped = [];
        $lines = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // +1 for the 0-based index, +1 for the header row.
            $itemName = trim($row['item'] ?? '');

            if ($itemName === '') {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => 'An item name is required.'];

                continue;
            }

            $item = $items->get(strtolower($itemName));

            if (! $item) {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => "Unknown item \"{$itemName}\"."];

                continue;
            }

            if (! $item->is_stockable) {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => "\"{$itemName}\" is not a stockable item."];

                continue;
            }

            $itemKey = strtolower($itemName);

            if (isset($seenItems[$itemKey])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => 'Duplicate item already used earlier in this file.'];

                continue;
            }

            // Marked before the row's own quantity/cost checks so a repeat
            // of an invalid row is still reported as a duplicate - the whole
            // file is rejected anyway, and the operator should see every
            // problem in one pass.
            $seenItems[$itemKey] = true;

            $validator = Validator::make([
                'quantity' => $row['quantity'] ?? '',
                'unit_cost_rate' => $row['unit_cost_rate'] ?? '',
            ], [
                'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
                'unit_cost_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            ]);

            if ($validator->fails()) {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => implode(' ', $validator->errors()->all())];

                continue;
            }

            $unitCostRate = trim($row['unit_cost_rate'] ?? '');

            // A raw material or finished good is valued the moment it comes
            // in (manufacturing MC8), so its opening row needs a cost. The
            // row is reported by row number, like every other bad row,
            // rather than surfacing as one opaque StockAdjustment::post()
            // failure for the whole file.
            if ($item->isPerpetual() && ($unitCostRate === '' || ! Quantity::of($unitCostRate)->isPositive())) {
                $skipped[] = ['row' => $rowNumber, 'name' => $itemName, 'reason' => "\"{$itemName}\" is a {$item->inventory_class->label()} item and needs a unit cost rate greater than zero."];

                continue;
            }

            $lines[] = [
                'item_id' => $item->id,
                'direction' => 'in',
                'reason_type' => 'opening',
                // Kept as the CSV's own text so App\Support\Money\Quantity
                // reads the exact decimal the operator typed; a float cast
                // here is what audit P0-5 was about.
                'quantity' => trim((string) $row['quantity']),
                'unit_cost_rate' => $unitCostRate === '' ? null : $unitCostRate,
                'remarks' => trim($row['remarks'] ?? '') === '' ? null : trim($row['remarks']),
            ];
        }

        // All-or-nothing: checked before postOpeningImport() so a bad file
        // never cancels the previous opening batch or writes anything. The
        // parser never returns an empty row set, so with no bad rows there
        // is always at least one line to post.
        // No `status` flash here: the page toasts every status as a success,
        // and the import panel already shows the failure and its rows.
        if ($skipped !== [] || $lines === []) {
            return redirect()->route('tenant.opening-stock.index')
                ->with('importResult', ['imported' => 0, 'skipped' => $skipped, 'replaced' => null]);
        }

        try {
            ['replaced' => $replaced] = StockAdjustment::postOpeningImport(
                $request->only(['date', 'store_id', 'branch_id', 'fiscal_year_id', 'reason']) + ['note' => 'Opening stock import'],
                $lines,
                $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            // The import form has no branch picker: a refused branch is
            // reported on its store field, a store outside the branch too.
            return back()->withErrors([BranchFormOptions::errorField($e, 'lines', 'store_id', 'store_id') => $e->getMessage()])->withInput();
        } catch (AuthorizationException $e) {
            return back()->withErrors(['reason' => $e->getMessage()])->withInput();
        }

        $imported = count($lines);
        $status = "Imported opening stock for {$imported} item(s).";

        if ($replaced !== null) {
            $status .= " The previous opening stock import (#{$replaced->id}) was cancelled and replaced.";
        }

        return redirect()->route('tenant.opening-stock.index')
            ->with('status', $status)
            ->with('importResult', ['imported' => $imported, 'skipped' => $skipped, 'replaced' => $replaced?->id]);
    }
}
