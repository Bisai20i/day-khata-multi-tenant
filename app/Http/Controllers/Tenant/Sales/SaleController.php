<?php

namespace App\Http\Controllers\Tenant\Sales;

use App\Enums\FiscalYearStatus;
use App\Exports\SalesExport;
use App\Http\Controllers\Concerns\OffersDocumentBranch;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Agent;
use App\Models\Area;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\PrintLog;
use App\Models\Project;
use App\Models\Sale;
use App\Models\SaleNoteTemplate;
use App\Models\SalesReturn;
use App\Models\Store;
use App\Models\User;
use App\Rules\OpenProject;
use App\Support\AmountInWords;
use App\Support\Billing\BillingException;
use App\Support\Billing\RoundOffAccountMissing;
use App\Support\Billing\RoundOffPosting;
use App\Support\Billing\SalesCorrectionService;
use App\Support\Branches\ActiveBranchSelection;
use App\Support\Branches\BranchAccounts;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchFormOptions;
use App\Support\Branches\BranchListFilter;
use App\Support\Branches\BranchStockDisplay;
use App\Support\Cbms\CbmsSendService;
use App\Support\Money\Money;
use App\Support\NepaliAmountInWords;
use App\Support\NepaliCalendar;
use App\Support\Printing\BrowserPrintPage;
use App\Support\Printing\NepaliSalesBill;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;

class SaleController extends Controller
{
    use OffersDocumentBranch;

    /**
     * Party ledgers (customers, suppliers, agents) live under these
     * subgroups. They are perfectly valid accounts, but never a bank, cash or
     * TDS account, so the settlement pickers exclude them - see
     * settlementAccounts().
     */
    public const PARTY_SUBGROUPS = ['Sundry Debtors', 'Sundry Creditors', 'Sales Agents'];

    /**
     * Sortable columns for the list (audit section 4 polish, "list ...
     * sorting"), whitelisted rather than taking `sort` straight off the
     * request - the same reasoning as `storeRules()`'s `Rule::in()` pickers
     * below: a raw column name from the browser must never reach `orderBy()`.
     *
     * @var array<string, string>
     */
    /**
     * How many copies one "Save & Print N copies" job may produce. A cap
     * exists because every copy is a rendered PDF page AND a print-log row:
     * an accidental 500 would both hang the request and pollute the print
     * log, and no counter in a shop needs more than a handful of sheets.
     */
    private const MAX_PRINT_COPIES = 5;

    private const SORTABLE_COLUMNS = [
        'date' => 'date',
        'invoice_number' => 'invoice_number',
        'total' => 'total',
    ];

    /**
     * Listing is server-side filtered (date range + customer + invoice
     * number search), sorted and paginated - same `when()`/
     * `paginate()->withQueryString()` shape Central\Tenants\TenantController
     * ::index() established, so it stays consistent across the app rather
     * than loading every sale unfiltered (a real usability problem once
     * invoice history grows).
     */
    public function index(Request $request): Response
    {
        return $this->renderList($request);
    }

    public function abbreviated(Request $request): Response
    {
        return $this->renderList($request, true);
    }

    /**
     * @param  array<string, mixed>  $extraProps  Added on top of the list's own props (edit() passes `editingSale`).
     * @param  Sale|null  $editing  The bill edit() opens: its own items, units, store and project stay
     *                              offered even if retired since it was posted (storeRules() accepts them).
     */
    private function renderList(Request $request, bool $abbreviatedOnly = false, array $extraProps = [], ?Sale $editing = null): Response
    {
        $filters = $this->listFilters($request);
        $settings = CompanySetting::current();
        $stockDisplay = BranchStockDisplay::fromRequest($request);

        // Branches (plan 12, BR12): the list, its totals row and the export
        // follow the top-bar switcher (filteredSalesQuery()); each row names
        // its branch only when several branches can appear.
        $sales = $this->filteredSalesQuery($filters, $request, false, $abbreviatedOnly)
            ->with([
                'customer:id,name,tpin,mobile_no,address',
                'agent:id,name',
                'store:id,name',
                'bankAccount:id,name',
                'tdsAccount:id,name',
                'creator:id,name',
                'fiscalYear:id,name',
                'project:id,code,name',
                'lines.item:id,name,code,unit,hs_code',
                'lines.itemUnit:id,name',
            ])
            ->when(BranchListFilter::columnVisible($request), fn ($query) => $query->with('branch:id,name,code'))
            // IRD hints, all in this one query (no per-row lookups): whether
            // the bill was ever printed, the kind of the correction or
            // cancellation credit note issued against it, and the number of
            // the bill that replaced it. Plain query-builder subqueries, so
            // a credit note or replacement filed in another branch still
            // counts (read outside the branch access scope).
            // Only in IRD mode: a company that has not opted in pays for none of it.
            ->when((bool) $settings->ird_mode_enabled, fn ($query) => $query
                ->withExists('printLogs as is_printed')
                ->withExists(['cbmsInvoiceLog as is_sent_to_ird' => fn ($logs) => $logs->where('status', 'sent')])
                // CBMS sync state for the read-only list badge (null = no log row): one correlated subquery, no N+1.
                ->withAggregate('cbmsInvoiceLog as cbms_status', 'status')
                ->addSelect([
                    'credit_note_kind' => DB::table('sales_returns')
                        ->select('sales_returns.credit_note_kind')
                        ->whereColumn('sales_returns.sale_id', 'sales.id')
                        ->where('sales_returns.status', 'posted')
                        ->whereNotNull('sales_returns.credit_note_kind')
                        ->orderByDesc('sales_returns.id')
                        ->limit(1),
                    'replaced_by_invoice' => DB::table('sales as replacements')
                        ->select('replacements.invoice_number')
                        ->whereColumn('replacements.replaces_sale_id', 'sales.id')
                        ->limit(1),
                ]))
            ->paginate(25)
            ->withQueryString();

        // Cheap per-row hints for the Edit / Correct actions: permission,
        // status and the IRD print lock only. The real blockers (returns,
        // receipts, closed year) cost several queries per bill, so edit(),
        // Sale::amend() and SalesCorrectionService check them instead.
        $mayEdit = (bool) $request->user()?->can('sales.edit');
        $mayCorrect = (bool) $request->user()?->can('sales.correct');
        $irdMode = (bool) $settings->ird_mode_enabled;
        $sales->through(function (Sale $sale) use ($mayEdit, $mayCorrect, $irdMode): Sale {
            $posted = $sale->status === 'posted';
            $irdLocked = $irdMode && ((bool) $sale->is_printed || (bool) $sale->is_sent_to_ird);

            $sale->ird_locked = $irdLocked;
            $sale->can_edit = $mayEdit && $posted && ! $irdLocked;
            // The correction form is opened through GET /sales/{id}/edit, which
            // is gated by sales.edit, so a hint without it would lead to a 403.
            $sale->can_correct = $irdLocked && $posted && $mayCorrect && $mayEdit
                && $sale->credit_note_kind === null && $sale->replaced_by_invoice === null;

            return $sale;
        });

        return Inertia::render('Tenant/Sales/Index', [
            'sales' => $sales,
            'abbreviatedOnly' => $abbreviatedOnly,
            'filters' => $filters,
            // Exact SQL sums over the same filtered/searched set the page
            // lists (never a page's worth of client-side addition), so the
            // totals row always ties to what is actually on screen (audit
            // section 4 polish, "list ... totals row").
            'totals' => $this->filteredTotals($filters, $request, $abbreviatedOnly),
            'customers' => Customer::query()->withCombinedFlag(['id', 'name', 'mobile_no', 'area_id', 'invoicing_mode'])->orderBy('name')->get(),
            'areas' => Area::options(),
            'items' => $this->itemsForPicker($stockDisplay, $editing),
            'itemCategories' => ItemCategory::query()->orderBy('name')->get(['id', 'name']),
            // What the picker's stock figures cover; null when not
            // multi-branch.
            'stockScope' => $stockDisplay->scope(),
            'bankAccounts' => $this->bankAccounts(),
            'tdsAccounts' => $this->settlementAccounts(),
            'stores' => $this->storeOptions($request, $editing),
            'agents' => Agent::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'commission_rate']),
            'noteTemplates' => SaleNoteTemplate::query()->orderBy('text')->get(['id', 'text']),
            // Optional cost centre. Only active projects are offered, plus an
            // edited bill's own project: its repost may keep it even when
            // completed or on hold since (storeRules(), Sale::issue()).
            'projects' => Project::query()
                ->where(fn (Builder $query) => $query->active()->when(
                    $editing?->project_id,
                    fn (Builder $own, mixed $projectId) => $own->orWhere('id', $projectId),
                ))
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
            'walkInCustomerId' => Customer::walkIn()?->id,
            'invoiceSettings' => [
                'default_vat_rate' => $settings->default_vat_rate,
                'default_store_id' => $settings->default_store_id,
                'active_invoice_type' => $settings->active_invoice_type ?? 'full',
                'round_off_enabled' => $settings->round_off_enabled,
                'round_off_precision' => $settings->round_off_precision,
            ],
            ...BranchFormOptions::props($request),
            ...$extraProps,
        ]);
    }

    /**
     * Read-only "Cancelled Sales List": the bills the normal list hides.
     * Same filters as index() (date range, customer, invoice number), newest
     * cancellation first. No pickers; rows carry what SaleViewModal renders
     * (same relations as index()) so the View button opens without a fetch.
     */
    public function cancelled(Request $request): Response
    {
        $filters = $this->listFilters($request);

        $sales = $this->filteredSalesQuery($filters, $request, true)
            ->reorder()
            ->orderByDesc('cancelled_at')
            ->orderByDesc('id')
            ->with([
                'customer:id,name,tpin,mobile_no,address',
                'canceller:id,name',
                'agent:id,name',
                'store:id,name',
                'bankAccount:id,name',
                'tdsAccount:id,name',
                'creator:id,name',
                'fiscalYear:id,name',
                'project:id,code,name',
                'lines.item:id,name,code,unit,hs_code',
                'lines.itemUnit:id,name',
            ])
            ->when(BranchListFilter::columnVisible($request), fn ($query) => $query->with('branch:id,name,code'))
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Tenant/Sales/Cancelled', [
            'sales' => $sales,
            'filters' => $filters,
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * @return array{from: ?string, to: ?string, customer_id: ?int, search: ?string, sort: string, sort_dir: string}
     */
    private function listFilters(Request $request): array
    {
        $sort = $request->string('sort')->toString();
        $sortDir = $request->string('sort_dir')->toString();

        return [
            'from' => $request->filled('from') ? $request->string('from')->toString() : null,
            'to' => $request->filled('to') ? $request->string('to')->toString() : null,
            'customer_id' => $request->filled('customer_id') ? (int) $request->input('customer_id') : null,
            // Invoice number search (audit section 4 polish, "list ...
            // search by invoice number") - a partial, case-insensitive match
            // against the stored number (C7), never a re-derived one.
            'search' => $request->filled('search') ? trim($request->string('search')->toString()) : null,
            'sort' => array_key_exists($sort, self::SORTABLE_COLUMNS) ? $sort : 'date',
            'sort_dir' => $sortDir === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * The list's query, shared by the page, its totals row and the export so
     * the three always agree. BranchListFilter narrows it to the switcher's
     * branch (no predicate at all for a company that is not multi-branch).
     *
     * @param  array{from: ?string, to: ?string, customer_id: ?int, search: ?string, sort: string, sort_dir: string}  $filters
     * @return Builder<Sale>
     */
    private function filteredSalesQuery(array $filters, Request $request, bool $cancelled = false, bool $abbreviatedOnly = false): Builder
    {
        $sortColumn = self::SORTABLE_COLUMNS[$filters['sort']];

        // Cancelled bills live on their own page (cancelled()), never in the
        // normal list, its totals or its export.
        return BranchListFilter::apply(Sale::query(), $request)
            ->when(
                $cancelled,
                fn ($query) => $query->where('status', 'cancelled'),
                fn ($query) => $query->where('status', '!=', 'cancelled')
                    ->when(
                        $abbreviatedOnly,
                        fn ($q) => $q->where('invoice_type', 'abbreviated'),
                        fn ($q) => $q->where('invoice_type', '!=', 'abbreviated'),
                    ),
            )
            ->when($filters['from'], fn ($query, string $from) => $query->whereDate('date', '>=', $from))
            ->when($filters['to'], fn ($query, string $to) => $query->whereDate('date', '<=', $to))
            ->when($filters['customer_id'], fn ($query, int $customerId) => $query->where('customer_id', $customerId))
            ->when($filters['search'], fn ($query, string $search) => $query->where('invoice_number', 'like', "%{$search}%"))
            ->orderBy($sortColumn, $filters['sort_dir'])
            ->orderByDesc('id');
    }

    /**
     * @param  array{from: ?string, to: ?string, customer_id: ?int, search: ?string, sort: string, sort_dir: string}  $filters
     * @return array<string, string>
     */
    private function filteredTotals(array $filters, Request $request, bool $abbreviatedOnly = false): array
    {
        // Cancelled invoices are already excluded by filteredSalesQuery(); the
        // explicit where below is a redundant guard so they never move the totals.
        $row = $this->filteredSalesQuery($filters, $request, false, $abbreviatedOnly)->reorder()->where('status', '!=', 'cancelled')->toBase()->selectRaw(
            'COALESCE(SUM(taxable_amount), 0) as taxable_amount, '
            .'COALESCE(SUM(nontaxable_amount), 0) as nontaxable_amount, '
            .'COALESCE(SUM(vat_amount), 0) as vat_amount, '
            .'COALESCE(SUM(round_off), 0) as round_off, '
            .'COALESCE(SUM(total), 0) as total'
        )->first();

        return [
            'taxable_amount' => Money::round($row->taxable_amount)->toString(),
            'nontaxable_amount' => Money::round($row->nontaxable_amount)->toString(),
            'vat_amount' => Money::round($row->vat_amount)->toString(),
            'round_off' => Money::round($row->round_off)->toString(),
            'total' => Money::round($row->total)->toString(),
        ];
    }

    /**
     * Export of the same filtered/sorted/searched set index() shows (audit
     * section 4 polish, "list export"), every row and never a paginated
     * page's worth. `format=csv` streams a .csv instead of the default
     * .xlsx - Laravel Excel infers the writer from the filename extension.
     */
    public function export(Request $request)
    {
        return $this->exportList($request);
    }

    public function abbreviatedExport(Request $request)
    {
        return $this->exportList($request, true);
    }

    private function exportList(Request $request, bool $abbreviatedOnly = false)
    {
        $filters = $this->listFilters($request);
        $extension = $request->query('format') === 'csv' ? 'csv' : 'xlsx';

        $rows = $this->filteredSalesQuery($filters, $request, false, $abbreviatedOnly)
            ->with(['customer:id,name', 'agent:id,name'])
            ->get()
            ->map(fn (Sale $sale): array => [
                'date' => $sale->date->format('Y-m-d'),
                'invoice_number' => $sale->invoice_number,
                'chalani_number' => $sale->chalani_number,
                'invoice_type' => ucfirst($sale->invoice_type),
                'customer' => $sale->customer?->name,
                'agent' => $sale->agent?->name,
                'payment_mode' => ucfirst($sale->payment_mode),
                'status' => ucfirst($sale->status),
                'taxable_amount' => $sale->taxable_amount,
                'nontaxable_amount' => $sale->nontaxable_amount,
                'vat_amount' => $sale->vat_amount,
                'round_off' => $sale->round_off,
                'total' => $sale->total,
            ]);

        $filename = $abbreviatedOnly ? "abbreviated-sales.{$extension}" : "sales.{$extension}";

        return Excel::download(new SalesExport($rows, $this->filteredTotals($filters, $request, $abbreviatedOnly)), $filename);
    }

    /**
     * Saves a note template (audit section 4 polish, "note templates and
     * per-line notes") - a tiny, admin-free CRUD any tenant user may grow,
     * matching how items/customers/etc. are already managed in this app.
     */
    public function storeNoteTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:500'],
        ]);

        SaleNoteTemplate::create($data);

        return back()->with('status', 'Note template saved.');
    }

    public function destroyNoteTemplate(SaleNoteTemplate $saleNoteTemplate): RedirectResponse
    {
        $saleNoteTemplate->delete();

        return back()->with('status', 'Note template deleted.');
    }

    /**
     * The item picker's payload. `sale_rate` is included so Create.vue can
     * prefill a line's rate the way the POS tiles already do (audit P2
     * "rate autofill: sale_rate not sent to Create"), and `current_stock` is
     * an exact 4dp Quantity string rather than a float, so the browser can
     * render it with formatQuantity() without ever doing decimal arithmetic.
     *
     * Stock here is the cross-store total, deliberately identical to
     * PosController's tiles (Sale::post() still enforces the per-store check
     * at posting time) so the same item never shows two different numbers on
     * two screens. In a multi-branch company both narrow the same way, to
     * the stores BranchStockDisplay covers (BR22 C1), so a restricted user
     * never sees another branch's stock.
     *
     * An edited bill ($editing) also gets its own items and units retired
     * since it was posted, as PurchaseController::edit() does: without them
     * the form could not show the line, and its preview would price it as
     * non-VATable at a 1:1 unit, so the total it submits would never match.
     *
     * @return Collection<int, Item>
     */
    private function itemsForPicker(BranchStockDisplay $stockDisplay, ?Sale $editing = null): Collection
    {
        $billLines = $editing?->lines()->get(['item_id', 'item_unit_id']) ?? collect();
        $billItemIds = $billLines->pluck('item_id')->unique()->values()->all();
        $billUnitIds = $billLines->pluck('item_unit_id')->filter()->unique()->values()->all();

        $items = Item::query()
            ->where(fn (Builder $query) => $query->where('is_active', true)->when($billItemIds !== [], fn (Builder $own) => $own->orWhereIn('id', $billItemIds)))
            ->orderBy('name')
            ->with(['units' => fn ($q) => $q->where(fn ($unit) => $unit->where('is_active', true)->when($billUnitIds !== [], fn ($own) => $own->orWhereIn('id', $billUnitIds)))->orderBy('name')])
            ->get(['id', 'name', 'unit', 'is_vatable', 'is_stockable', 'barcode', 'sale_rate', 'hs_code', 'min_stock']);

        $stock = Item::currentStockByItem($items->pluck('id')->all(), $stockDisplay->storeIds());

        return $items->map(function (Item $item) use ($stock) {
            $item->current_stock = $item->is_stockable
                ? ($stock[$item->id] ?? null)?->toString()
                : null;

            return $item;
        });
    }

    /**
     * The store dropdown: OffersDocumentBranch's active stores, plus an
     * edited bill's own store when it has been retired since, in the same
     * row shape, so the form still shows where the bill was sold from.
     *
     * @return Collection<int, mixed>
     */
    private function storeOptions(Request $request, ?Sale $editing): Collection
    {
        $stores = $this->branchStoreOptions($request);
        $retiredOwnStore = $editing?->store_id === null
            ? null
            : Store::query()->whereKey($editing->store_id)->where('is_active', false)->first(['id', 'name', 'branch_id']);

        if ($retiredOwnStore === null) {
            return $stores;
        }

        $row = ActiveBranchSelection::isMultiBranch($request) && $request->user() instanceof User
            ? ['id' => $retiredOwnStore->id, 'name' => $retiredOwnStore->name, 'branch_id' => (int) $retiredOwnStore->branch_id, 'is_branch_default' => false]
            : ['id' => $retiredOwnStore->id, 'name' => $retiredOwnStore->name];

        return $stores->push($row)->sortBy(fn (mixed $store): string => (string) data_get($store, 'name'))->values();
    }

    /**
     * @return Collection<int, Account>
     */
    private function bankAccounts(): Collection
    {
        return Account::bankAccountQuery()->orderBy('name')->get(['id', 'code', 'name']);
    }

    /**
     * Accounts that may hold a settlement: cash, bank and TDS ledgers.
     *
     * The chart of accounts has no dedicated "Bank" or "TDS" group, so
     * eligibility is defined by what an account cannot be: a Profit & Loss
     * account (income or expense) never holds money, and a party ledger
     * (customer, supplier, agent) is the other side of the transaction, not
     * the account it settles into. Picking one of those was the audit's
     * "bank, TDS and refund pickers filtered by account type" gap; the same
     * rule is applied again server-side in store(), since a filtered picker
     * is a convenience, not a control.
     *
     * @return Collection<int, Account>
     */
    private function settlementAccounts(): Collection
    {
        return $this->settlementAccountQuery()->orderBy('name')->get(['id', 'code', 'name']);
    }

    /**
     * @return Builder<Account>
     */
    private function settlementAccountQuery(): Builder
    {
        return Account::query()
            ->where(function (Builder $query) {
                $query->whereHas('group.accountHead', fn (Builder $head) => $head->where('is_profit_and_loss', false))
                    ->orWhereHas('subgroup.accountGroup.accountHead', fn (Builder $head) => $head->where('is_profit_and_loss', false));
            })
            ->whereDoesntHave('subgroup', fn (Builder $subgroup) => $subgroup->whereIn('name', self::PARTY_SUBGROUPS))
            // Inter-Branch Clearing is a balance-sheet account only the system
            // posts (BranchAccounts, invariant I3), never a settlement account.
            ->where(fn (Builder $query) => $query->whereNull('code')->orWhereNotIn('code', BranchAccounts::CONTROL_CODES));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->storeRules(), ['date.before_or_equal' => 'The bill date cannot be in the future.']);
        $data['is_export'] = $request->boolean('is_export');

        try {
            $sale = Sale::post(
                Arr::except($data, ['lines']),
                $data['lines'],
                $request->user(),
            );
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->postingFailure($e, $data);
        }

        // C11: the posted document identifies itself in the flash, so the page
        // can open its print view directly instead of guessing the newest id
        // out of the list it was redirected to (audit P0-6, which made every
        // POS sale throw and left the posted cart on screen).
        return redirect()->route('tenant.sales.index')
            ->with('status', 'Sale posted.')
            ->with('created', [
                'type' => 'sale',
                'id' => $sale->id,
                'print_url' => route('tenant.sales.print', $sale),
                'receipt' => $this->receiptPayload($sale),
            ]);
    }

    /**
     * The sales list with the entry form open on an existing bill (the
     * entry form is a component of Tenant/Sales/Index, not a page of its
     * own), so the edit form gets every prop a new bill gets plus
     * `editingSale`. A bill that cannot be edited goes back to its list
     * with the reasons on the `sale` error key.
     */
    public function edit(Request $request, Sale $sale): Response|RedirectResponse
    {
        $abbreviatedOnly = $sale->invoice_type === 'abbreviated';

        // IRD mode: an issued (printed) bill is never edited in place. The
        // same entry form opens in "correcting" mode instead, and its save
        // goes to correct() (credit note plus a replacement bill).
        if (CompanySetting::irdModeEnabled() && $sale->isFinalized()) {
            $blockers = $request->user()?->can('sales.correct')
                ? SalesCorrectionService::blockers($sale)
                : ['You do not have permission to correct issued sales bills.'];

            if ($blockers !== []) {
                return redirect()->route($abbreviatedOnly ? 'tenant.sales.abbreviated' : 'tenant.sales.index')
                    ->withErrors(['sale' => 'This invoice has been printed under IRD rules and cannot be corrected. '.implode(' ', $blockers)]);
            }

            return $this->renderList($request, $abbreviatedOnly, [
                // `correcting` rides inside the payload: Create.vue reads it
                // from the `editing` object it is handed.
                'editingSale' => $this->editingSalePayload($sale) + ['correcting' => true],
            ], $sale);
        }

        if (($blockers = $sale->editBlockers()) !== []) {
            return redirect()->route($abbreviatedOnly ? 'tenant.sales.abbreviated' : 'tenant.sales.index')
                ->withErrors(['sale' => 'This sale cannot be edited. '.implode(' ', $blockers)]);
        }

        return $this->renderList($request, $abbreviatedOnly, [
            'editingSale' => $this->editingSalePayload($sale),
        ], $sale);
    }

    /**
     * Saves an edited bill: the same validation as store(), then
     * Sale::amend() (reverse & repost under the same invoice number). Errors
     * land on the same fields store() uses.
     */
    public function update(Request $request, Sale $sale): RedirectResponse
    {
        $data = $request->validate($this->storeRules($sale), [
            'date.before_or_equal' => 'The bill date cannot be in the future.',
            'edit_count' => 'This form is out of date. Reload the page and try again.',
        ]);
        $data['is_export'] = $request->boolean('is_export');

        try {
            $sale = $sale->amend(
                Arr::except($data, ['lines']),
                $data['lines'],
                $request->user(),
            );
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->postingFailure($e, $data);
        }

        $route = $sale->invoice_type === 'abbreviated' ? 'tenant.sales.abbreviated' : 'tenant.sales.index';

        // Same C11 payload as store(), so "Save & Print" works on an edit.
        return redirect()->route($route)
            ->with('status', "Sale {$sale->invoice_number} updated.")
            ->with('created', [
                'type' => 'sale',
                'id' => $sale->id,
                'edited' => true,
                'print_url' => route('tenant.sales.print', $sale),
                'receipt' => $this->receiptPayload($sale),
            ]);
    }

    /**
     * IRD correction of an issued (printed) bill, saved from the entry form
     * edit() opened in "correcting" mode: a full-value credit note against
     * the original and a replacement bill dated today under a new number
     * (SalesCorrectionService). The original is left exactly as issued.
     * Errors land on the same fields store() and update() use.
     */
    public function correct(Request $request, Sale $sale): RedirectResponse
    {
        $data = $request->validate([
            ...$this->storeRules($sale),
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'date.before_or_equal' => 'The bill date cannot be in the future.',
        ]);
        $data['is_export'] = $request->boolean('is_export');

        try {
            ['credit_note' => $creditNote, 'replacement' => $replacement] = SalesCorrectionService::correct(
                $sale,
                Arr::except($data, ['lines', 'reason', 'edit_count']),
                $data['lines'],
                $data['reason'],
                $request->user(),
            );
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->postingFailure($e, $data);
        }

        $route = $replacement->invoice_type === 'abbreviated' ? 'tenant.sales.abbreviated' : 'tenant.sales.index';

        // Same C11 payload as store(), naming the replacement bill, so
        // "Save & Print" prints the new invoice.
        return redirect()->route($route)
            ->with('status', "Invoice {$sale->invoice_number} corrected: credit note {$creditNote->documentNumber()} and replacement invoice {$replacement->invoice_number} issued.")
            ->with('created', [
                'type' => 'sale',
                'id' => $replacement->id,
                'print_url' => route('tenant.sales.print', $replacement),
                'receipt' => $this->receiptPayload($replacement),
            ]);
    }

    /**
     * Where a refused posting (store()) or edit (update()) shows its reason.
     *
     * @param  array<string, mixed>  $data  The validated request.
     *
     * @throws ValidationException For the errors that belong to one specific field.
     */
    private function postingFailure(InvalidArgumentException|AuthorizationException $e, array $data): RedirectResponse
    {
        if ($e instanceof BillingException) {
            // The browser previewed one total and the server computed another,
            // so the bill on screen is not the bill being saved (C8). Surfaced
            // on the `expected_total` field rather than as a generic line
            // error, so the form can point at the totals panel.
            if ($e->reason === BillingException::REASON_TOTAL_MISMATCH) {
                throw ValidationException::withMessages([
                    'expected_total' => 'The bill total changed. Please review it before saving.',
                ]);
            }

            // A negative Round Off that takes the bill to zero or below is the
            // Round Off field's problem, not a line's.
            if ($e->reason === BillingException::REASON_TOTAL_NOT_POSITIVE && RoundOffPosting::isNegativeInput($data['round_off'] ?? null)) {
                throw ValidationException::withMessages(['round_off' => 'Round off cannot take the bill total to zero or below.']);
            }

            return back()->withErrors(['lines' => $e->getMessage()])->withInput();
        }

        if ($e instanceof RoundOffAccountMissing) {
            throw ValidationException::withMessages(['round_off' => $e->getMessage()]);
        }

        if ($e instanceof InvalidArgumentException) {
            // A refused branch belongs on the branch picker and a store of
            // another branch on the store field (plan 12, BR12); everything
            // else stays under `lines` as before.
            return back()->withErrors([BranchFormOptions::errorField($e, 'lines', 'branch_id', 'store_id') => $e->getMessage()])->withInput();
        }

        // The fiscal-year guard now lives inside JournalVoucher::write()
        // (C4), and it raises an AuthorizationException - not an
        // InvalidArgumentException - when someone who is not an admin
        // posts into a year that was reopened for correction. Shown on the
        // date field, since the date is what put the bill in that year.
        // The voucher's own branch check (I6) also raises one; that is the
        // branch picker's problem.
        return back()->withErrors([BranchFormOptions::errorField($e, 'date') => $e->getMessage()])->withInput();
    }

    /**
     * The stored bill in the shape the entry form submits (storeRules()),
     * so the edit form can start from exactly what was posted. Every money,
     * quantity and rate value is the exact decimal string its Decimal cast
     * returns, never a float. `discount` is the raw percentage for a
     * percentage discount (as stored), the rupee amount otherwise.
     *
     * @return array<string, mixed>
     */
    private function editingSalePayload(Sale $sale): array
    {
        $lines = $sale->lines()->orderBy('id')->get();
        $idOrNull = static fn (mixed $id): ?int => $id === null ? null : (int) $id;

        return [
            'id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'invoice_type' => $sale->invoice_type,
            'is_export' => (bool) $sale->is_export,
            // Sent back with the save: Sale::amend() refuses it when someone
            // else edited the bill after this form was opened.
            'edit_count' => (int) $sale->edit_count,
            'date' => $sale->date->format('Y-m-d'),
            'customer_id' => (int) $sale->customer_id,
            'payment_mode' => $sale->payment_mode,
            'bank_account_id' => $idOrNull($sale->bank_account_id),
            'cash_amount' => $sale->cash_amount,
            'bank_amount' => $sale->bank_amount,
            'discount' => $sale->discount,
            'discount_type' => $sale->discount_type ?? 'flat',
            'tds_account_id' => $idOrNull($sale->tds_account_id),
            'tds_amount' => $sale->tds_amount,
            'round_off' => $sale->round_off,
            'agent_id' => $idOrNull($sale->agent_id),
            'commission_amount' => $sale->commission_amount,
            'narration' => $sale->narration,
            'chalani_number' => $sale->chalani_number,
            'store_id' => $idOrNull($sale->store_id),
            'branch_id' => $idOrNull($sale->branch_id),
            'project_id' => $idOrNull($sale->project_id),
            'lines' => $lines->map(fn ($line): array => [
                'item_id' => (int) $line->item_id,
                'item_unit_id' => $idOrNull($line->item_unit_id),
                'quantity' => $line->quantity,
                'rate' => $line->rate,
                'discount' => $line->discount,
                'discount_type' => $line->discount_type ?? 'flat',
                'bonus_quantity' => $line->bonus_quantity,
            ])->all(),
        ];
    }

    /**
     * The stored sale, shaped for the POS "Sale complete" confirmation.
     *
     * C8 requires a posted document to be rendered from stored server values.
     * The POS used to show a snapshot of what the cart looked like just before
     * submitting, which could differ from the bill that was actually saved -
     * and did, by a paisa, on every bill the old float preview got wrong
     * (P0-8). The change owed is the only figure the browser still works out
     * itself, because cash tendered at the counter is not part of the bill.
     *
     * @return array<string, mixed>
     */
    private function receiptPayload(Sale $sale): array
    {
        $sale->loadMissing(['lines.item:id,name,unit', 'lines.itemUnit:id,name']);

        [$cashSettled, $bankSettled] = match ($sale->payment_mode) {
            'cash' => [Money::of($sale->total)->minus(Money::of($sale->tds_amount)), Money::zero()],
            'bank' => [Money::zero(), Money::of($sale->total)->minus(Money::of($sale->tds_amount))],
            'partial' => [Money::of($sale->cash_amount ?? '0'), Money::of($sale->bank_amount ?? '0')],
            default => [Money::zero(), Money::zero()],
        };

        return [
            'invoice_number' => $sale->invoice_number,
            'date' => $sale->date->format('Y-m-d'),
            'date_bs' => NepaliCalendar::formatBs($sale->date),
            'customer_name' => $sale->buyer_name,
            'is_export' => (bool) $sale->is_export,
            'payment_mode' => $sale->payment_mode,
            'lines' => $sale->lines->map(fn ($line): array => [
                'name' => $line->item->name,
                'unit' => $line->itemUnit?->name ?? $line->item->unit,
                'quantity' => $line->quantity,
                'rate' => $line->rate,
                'line_total' => $line->line_total,
            ])->all(),
            'taxable_amount' => $sale->taxable_amount,
            'nontaxable_amount' => $sale->nontaxable_amount,
            'vat_amount' => $sale->vat_amount,
            'tds_amount' => $sale->tds_amount,
            'round_off' => $sale->round_off,
            'total' => $sale->total,
            'cash_settled' => $cashSettled->toString(),
            'bank_settled' => $bankSettled->toString(),
            'outstanding' => $sale->outstandingAmount()->toString(),
        ];
    }

    /**
     * Validation rules for posting a sale.
     *
     * Decimal places are capped to what the columns actually store (audit
     * P0-5): quantities, rates and conversion factors at 4, money and
     * percentages at 2. Before this, a quantity of 0.00004 at Rs 1,000,000
     * charged Rs 40 and stored a quantity of 0.0000 with no stock movement.
     *
     * `rate` is required rather than defaulted: a blank rate used to become
     * a silent zero, which posts a free line onto a real invoice.
     *
     * `vat_rate` is deliberately absent - the rate always comes from
     * CompanySetting::default_vat_rate (see Sale::post()), never from the
     * browser.
     *
     * $editing is the bill update() saves. Its own items, store and project
     * stay valid even if retired since it was posted (the repost only
     * replays what the bill already carried); any OTHER retired one is still
     * refused. It must also send back the `edit_count` it was opened at, for
     * Sale::amend()'s stale-form check.
     *
     * @return array<string, mixed>
     */
    private function storeRules(?Sale $editing = null): array
    {
        $settlementAccount = Rule::in($this->settlementAccountQuery()->pluck('id')->all());
        $bankAccount = Rule::in(Account::bankAccountQuery()->pluck('id')->all());
        $billItemIds = $editing?->lines()->pluck('item_id')->unique()->values()->all() ?? [];
        $billStoreId = $editing?->store_id;

        return [
            ...($editing !== null ? ['edit_count' => ['required', 'integer', 'min:0']] : []),
            'customer_id' => ['required', 'exists:customers,id'],
            // Optional override; Sale::resolveInvoiceType() enforces the
            // customer's invoicing_mode and falls back to company settings.
            'invoice_type' => ['nullable', 'string', 'in:full,abbreviated,pan'],
            // Export (zero-rated) tax invoice. Only a full tax invoice can be
            // an export: an abbreviated or PAN bill is refused here, and
            // Sale::post() re-checks the type it finally resolves.
            'is_export' => ['nullable', 'boolean', function (string $attribute, mixed $value, Closure $fail) use ($editing): void {
                if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    return;
                }

                $requested = request()->input('invoice_type');

                // The company-default PAN check only applies to a new bill: an
                // edit or correction keeps its own (locked) invoice type, which
                // Sale::resolveExportFlag() re-validates.
                if (in_array($requested, ['abbreviated', 'pan'], true)
                    || ($editing === null && CompanySetting::current()->active_invoice_type === 'pan')) {
                    $fail('Only a full tax invoice can be marked as an export.');
                }
            }],
            'chalani_number' => ['nullable', 'string', 'max:100'],
            'date' => ['required', 'date', 'before_or_equal:'.now('Asia/Kathmandu')->toDateString()],
            'payment_mode' => ['required', 'in:cash,bank,partial,credit'],
            'bank_account_id' => ['nullable', 'integer', $bankAccount],
            // Retired stores and items cannot take new documents (flags G-13).
            'store_id' => ['nullable', 'integer', Rule::exists('stores', 'id')->where(
                fn ($query) => $query->where('is_active', true)->when($billStoreId !== null, fn ($own) => $own->orWhere('id', $billStoreId)),
            )],
            // Sent by the branch picker of a multi-branch company (BR12),
            // absent otherwise: Sale::post() falls back to the store's
            // branch, then the user's posting branch, and refuses a store of
            // another branch or a branch the user cannot use.
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            // Optional project (cost centre); Sale::post() stamps it on the
            // sale and on every line of its voucher.
            'project_id' => ['nullable', 'integer', new OpenProject($editing?->project_id)],
            'discount' => ['nullable', 'decimal:0,2', 'min:0'],
            'discount_type' => ['nullable', 'in:percentage,flat'],
            'cash_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'bank_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'tds_account_id' => ['nullable', 'integer', $settlementAccount],
            'tds_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            // Signed (+ adds to the bill, - reduces it), so deliberately no
            // `min`. Sale::post() zeroes it unless the tenant enabled Round Off.
            'round_off' => ['nullable', 'numeric', 'decimal:0,2', 'between:-'.CompanySetting::ROUND_OFF_LIMIT.','.CompanySetting::ROUND_OFF_LIMIT],
            // A commission needs someone to pay it to (flags G-15).
            'agent_id' => ['nullable', 'exists:agents,id', Rule::requiredIf(fn (): bool => is_numeric(request()->input('commission_amount')) && BigDecimal::of((string) request()->input('commission_amount'))->isPositive())],
            'commission_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'narration' => ['nullable', 'string', 'max:255'],
            'expected_total' => ['nullable', 'decimal:0,2'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', Rule::exists('items', 'id')->where(
                fn ($query) => $query->where('is_active', true)->when($billItemIds !== [], fn ($own) => $own->orWhereIn('id', $billItemIds)),
            )],
            // Null/omitted means the item's own base unit - Sale::post()
            // resolves this against the item's own ItemUnit rows (and
            // rejects a unit that belongs to a different item), so no
            // cross-item ownership check is needed here.
            'lines.*.item_unit_id' => ['nullable', 'integer', 'exists:item_units,id'],
            // Negative allowed on purpose: a negative-quantity line is how
            // this app models an in-bill return/adjustment line (legacy
            // parity) - Sale::post() reduces revenue/VAT by the (negative)
            // line total and, via Item::recordStockMovement()'s fixed
            // StockMovementType::Sale direction, correctly nets the stock
            // effect back to a restock instead of a sale. Only exactly zero
            // is meaningless and rejected.
            'lines.*.quantity' => ['required', 'decimal:0,4', Rule::notIn([0, '0', '0.0', '0.00', '0.000', '0.0000'])],
            'lines.*.rate' => ['required', 'decimal:0,4', 'min:0'],
            'lines.*.discount' => ['nullable', 'decimal:0,2', 'min:0'],
            'lines.*.discount_type' => ['nullable', 'in:percentage,flat'],
            // Bonus/free quantity (audit section 3 "Sales"): moves stock,
            // never money - Sale::post() keeps it entirely out of
            // DocumentCalculator's input.
            'lines.*.bonus_quantity' => ['nullable', 'decimal:0,4', 'min:0'],
        ];
    }

    public function cancel(Request $request, Sale $sale): RedirectResponse
    {
        $irdMode = CompanySetting::irdModeEnabled();

        $data = $request->validate([
            'reason' => ['required', 'string', ...($irdMode ? ['min:10'] : []), 'max:500'],
        ]);

        try {
            // IRD mode: an issued (printed) bill is never cancelled in place;
            // a full-value credit note offsets it and it stays posted.
            // Sale::cancel() refuses a finalized bill itself, so a print that
            // lands after this check still cannot slip through.
            if ($irdMode && $sale->isFinalized()) {
                $creditNote = SalesCorrectionService::cancelWithCreditNote($sale, $data['reason'], $request->user());
                $status = "Invoice {$sale->invoice_number} cancelled by credit note {$creditNote->documentNumber()}.";
            } else {
                $sale->cancel($request->user(), $data['reason']);
                $status = 'Sale cancelled.';
            }
        } catch (InvalidArgumentException|AuthorizationException $e) {
            // Both shapes the fiscal-year guard can fail with (C4): closed or
            // missing year raises InvalidArgumentException, a non-admin on a
            // reopened year raises AuthorizationException. Either way the
            // cashier gets the reason on the form, not an error page.
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        $route = $sale->invoice_type === 'abbreviated' ? 'tenant.sales.abbreviated' : 'tenant.sales.index';

        return redirect()->route($route)->with('status', $status);
    }

    /**
     * Streams a printable PDF invoice inline (not a forced download), so it
     * opens in a new browser tab from a plain anchor link on the Index page.
     *
     * Everything printed comes from the stored row: the invoice number issued
     * at posting, the buyer as they were on the bill, and the totals as they
     * were computed - never re-derived from the current settings or the live
     * customer (C7, C9, audit P0-8 and the "Invoice and IRD compliance"
     * cluster). PrintLog::record() returns the copy number, so a reprint is
     * stamped as a copy rather than passing as a second original.
     *
     * "Save & Print N copies" (audit section 4 polish): `?copies=N` renders
     * the bill N times into ONE streamed document, one copy per page, and
     * records N separate print-log rows - so the first sheet of a brand new
     * bill is the Original and sheets 2..N are stamped "Copy of Original"
     * with their own numbers (C9). Recording one row per sheet, rather than
     * one row for the whole job, is what keeps the print-log report an
     * honest count of how many pieces of paper carry this invoice.
     *
     * With the Nepali sales bill enabled the same render is returned as an
     * HTML page that opens the browser's print dialog, instead of a PDF.
     */
    public function print(Request $request, Sale $sale): HttpResponse
    {
        $company = CompanySetting::current();
        $copies = min(max($request->integer('copies', 1), 1), self::MAX_PRINT_COPIES);
        $nepali = $company->nepali_sales_bill_enabled ? new NepaliSalesBill : null;

        // The first print is what locks a bill under IRD rules, so it must
        // never interleave with an edit: the row is re-read under the same
        // lock Sale::amend() takes, and the print-log rows are written and
        // every copy rendered from that re-read row before the lock is
        // released. Either the edit commits first and the paper shows the
        // edited bill, or the print commits first and the edit is refused.
        // The PDF itself is built inside the transaction too: if dompdf fails,
        // the print-log rows roll back, so a bill is never locked (and its
        // "Original" burned) without a printout having been produced.
        return DB::transaction(function () use ($request, $sale, $company, $copies, $nepali): HttpResponse {
            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();
            $locked->load(['customer', 'agent', 'bankAccount', 'lines.item', 'lines.itemUnit', 'journalVoucher', 'fiscalYear']);

            $viewData = [
                'sale' => $locked,
                'company' => $company,
                'documentNumber' => $locked->invoice_number ?? "#{$locked->id}",
                'documentDate' => $locked->date->format('Y-m-d'),
                'dateAd' => $locked->date->format('Y-m-d'),
                'dateBs' => NepaliCalendar::formatBs($locked->date),
                'fiscalYearName' => $locked->fiscalYear?->name,
                'amountInWords' => $nepali ? NepaliAmountInWords::rupees(Money::of($locked->total)) : AmountInWords::rupees(Money::of($locked->total)),
                // Multi-branch only; null keeps a single-branch bill unchanged.
                ...$this->printBranch($request, $locked),
                ...($nepali?->viewData($company) ?? []),
            ];

            $rendered = [];

            for ($copy = 0; $copy < $copies; $copy++) {
                $rendered[] = view(
                    $this->saleView($company),
                    // The CANCELLED stamp is a body-level fixed element that
                    // dompdf repeats on every page; stitched copies would stack
                    // one per copy, so only the first copy carries it.
                    $viewData + ['copyNumber' => PrintLog::record($locked, $request->user()), 'showCancelledStamp' => $copy === 0],
                )->render();
            }

            // stream() builds the PDF right here, or the browser page when an
            // English bill carries a Nepali name.
            return $nepali
                ? response($this->browserPage($this->stitchedCopies($rendered), $company, autoPrint: true), 200, ['Content-Type' => 'text/html; charset=UTF-8'])
                : $this->salePdf($rendered, $company)->stream("sale-{$sale->id}.pdf");
        });
    }

    /**
     * Show a single sale's details.
     */
    public function show(Request $request, Sale $sale): mixed
    {
        $sale->load([
            'customer:id,name,tpin,mobile_no,address',
            'agent:id,name',
            'store:id,name',
            'branch:id,name,code',
            'bankAccount:id,name',
            'tdsAccount:id,name',
            'creator:id,name',
            'fiscalYear:id,name',
            'project:id,code,name',
            'lines.item:id,name,code,unit,hs_code',
            'lines.itemUnit:id,name',
        ]);

        if ($request->wantsJson()) {
            // One bill, so the full blocker check is affordable here: the
            // view modal can show why Edit is unavailable.
            $editBlockers = $sale->editBlockers();
            $sale->edit_blockers = $editBlockers;
            $sale->is_export = (bool) $sale->is_export;
            $sale->can_edit = (bool) $request->user()?->can('sales.edit') && $sale->status === 'posted' && $editBlockers === [];

            // IRD: the print lock, whether a correction or credit-note
            // cancellation is possible now (and if not, why), and the links
            // to the credit note and the replacement bill. Read outside the
            // branch access scope: a credit note or replacement filed in
            // another branch still belongs to this bill.
            $irdLocked = $sale->isIrdLocked();
            $correctionBlockers = $irdLocked ? SalesCorrectionService::blockers($sale) : [];
            $sale->ird_locked = $irdLocked;
            $sale->correction_blockers = $correctionBlockers;
            $sale->can_correct = $irdLocked && (bool) $request->user()?->can('sales.correct') && (bool) $request->user()?->can('sales.edit') && $correctionBlockers === [];
            // Read-only CBMS sync state for the badge; tenant staff cannot retry
            // (central admins do), so only the status and a needs-attention flag.
            // The log's error_message is internal (IRD excerpts, exception text,
            // operator notes) and is deliberately never sent to tenant staff.
            $sale->cbms_status = null;
            $sale->cbms_needs_attention = false;
            // The lookup only matters for a company in IRD mode.
            if (CompanySetting::irdModeEnabled()) {
                $cbmsLog = $sale->cbmsInvoiceLog()->first(['id', 'sale_id', 'status', 'error_message']);
                $sale->cbms_status = $cbmsLog?->status;
                // A transport failure is retried automatically and needs no action.
                $sale->cbms_needs_attention = $cbmsLog !== null && (
                    $cbmsLog->status === CbmsInvoiceLog::STATUS_NEEDS_REVIEW
                    || ($cbmsLog->status === CbmsInvoiceLog::STATUS_FAILED
                        && ! str_starts_with((string) $cbmsLog->error_message, CbmsSendService::UNREACHABLE_MARKER))
                );

                BranchContext::unrestricted(function () use ($sale): void {
                    $sale->credit_note_kind = SalesReturn::query()
                        ->where('sale_id', $sale->id)
                        ->where('status', 'posted')
                        ->whereNotNull('credit_note_kind')
                        ->orderByDesc('id')
                        ->value('credit_note_kind');
                    $sale->replaces_invoice_number = $sale->replaces_sale_id === null
                        ? null
                        : Sale::query()->whereKey($sale->replaces_sale_id)->value('invoice_number');
                    $sale->replacement_invoice_number = $sale->replacement()->value('invoice_number');
                });
            }

            // Who printed this bill, and when: the same audit data the Print
            // Log report shows, so only for users who may see that report.
            $sale->print_history = $request->user()?->can('print_log.view')
                ? $sale->printLogs()
                    ->with('printedBy:id,name')
                    ->orderBy('copy_number')
                    ->get()
                    ->map(fn (PrintLog $log): array => [
                        'copy_number' => $log->copy_number,
                        'printed_at' => $log->printed_at?->toIso8601String(),
                        'printed_by_name' => $log->printedBy?->name,
                        'method' => $log->method,
                        'ip_address' => $log->ip_address,
                    ])
                    ->values()
                    ->all()
                : [];

            return response()->json($sale);
        }

        if ($sale->status === 'cancelled') {
            return redirect()->route('tenant.sales.cancelled', [
                'search' => $sale->invoice_number,
                'view' => $sale->id,
            ]);
        }

        $route = $sale->invoice_type === 'abbreviated' ? 'tenant.sales.abbreviated' : 'tenant.sales.index';

        return redirect()->route($route, [
            'search' => $sale->invoice_number,
            'view' => $sale->id,
        ]);
    }

    /**
     * The "Estimate" preview, reached from the POS cart (POST /pos/estimate)
     * and the sales entry form (POST /sales/estimate): the bill, rendered
     * through the very same views as print() above but from an unsaved
     * Sale::estimate(), so the customer sees the layout and the figures the
     * invoice will carry.
     *
     * It is not an invoice and must not pass for one: nothing is posted, no
     * invoice number exists yet (the series stays gapless), no print-log row
     * is written, and the views swap the title and the Original/Copy stamp
     * for an "Estimate" marking via `isEstimate`.
     */
    public function estimate(Request $request): HttpResponse
    {
        $data = $request->validate([
            ...Arr::only($this->storeRules(), [
                'customer_id', 'invoice_type', 'is_export', 'chalani_number', 'date', 'discount', 'discount_type',
                'cash_amount', 'bank_amount', 'tds_amount', 'round_off', 'narration',
                'lines', 'lines.*.item_id', 'lines.*.item_unit_id', 'lines.*.quantity', 'lines.*.rate',
                'lines.*.discount', 'lines.*.discount_type', 'lines.*.bonus_quantity',
            ]),
            // A preview posts nothing, so any existing item will do: the entry
            // form of an edited bill may still carry an item retired since it
            // was posted, which store()/update() judge for themselves.
            'lines.*.item_id' => ['required', 'exists:items,id'],
            'payment_mode' => ['nullable', 'in:cash,bank,partial,credit'],
        ], ['date.before_or_equal' => 'The bill date cannot be in the future.']);
        $data['is_export'] = $request->boolean('is_export');

        try {
            $sale = Sale::estimate(Arr::except($data, ['lines']), $data['lines']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['lines' => $e->getMessage()]);
        }

        $company = CompanySetting::current();
        $nepali = $company->nepali_sales_bill_enabled ? new NepaliSalesBill : null;

        $html = view($this->saleView($company), [
            'sale' => $sale,
            'company' => $company,
            'documentNumber' => '-',
            'documentDate' => $sale->date->format('Y-m-d'),
            'dateAd' => $sale->date->format('Y-m-d'),
            'dateBs' => NepaliCalendar::formatBs($sale->date),
            // The year the bill would be posted into (JournalVoucher::post()).
            'fiscalYearName' => FiscalYear::query()->where('status', FiscalYearStatus::Open)->value('name'),
            'amountInWords' => $nepali ? NepaliAmountInWords::rupees(Money::of($sale->total)) : AmountInWords::rupees(Money::of($sale->total)),
            'isEstimate' => true,
            ...($nepali?->viewData($company) ?? []),
        ])->render();

        // No auto-print: the preview modal shows the page and has its own Print button.
        if ($nepali || BrowserPrintPage::isNeededFor($html)) {
            return response($this->browserPage($html, $company, autoPrint: false), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        return $this->salePdf([$html], $company)->stream('estimate.pdf');
    }

    /**
     * Thermal paper sizes get a lightweight narrow-column receipt layout
     * instead of the full A4/A5 letterhead invoice.
     */
    private function saleView(CompanySetting $company): string
    {
        return $this->isThermal($company) ? 'pdf.sale-receipt' : 'pdf.sale';
    }

    private function isThermal(CompanySetting $company): bool
    {
        return in_array($company->print_paper_size, ['58mm', '80mm'], true);
    }

    private function browserPage(string $html, CompanySetting $company, bool $autoPrint): string
    {
        return BrowserPrintPage::render($html, $this->isThermal($company) ? $company->print_paper_size : null, $autoPrint);
    }

    /**
     * One PDF from the rendered copies. dompdf has no built-in 58mm/80mm
     * paper preset, so the thermal width is passed as an explicit
     * [x1, y1, x2, y2] point box (1mm ~ 2.83pt) with a generous unbounded
     * height for a continuous thermal roll.
     *
     * @param  list<string>  $rendered
     */
    private function salePdf(array $rendered, CompanySetting $company): DomPdf
    {
        $pdf = Pdf::loadHTML($this->stitchedCopies($rendered));

        if ($this->isThermal($company)) {
            $width = $company->print_paper_size === '58mm' ? 164 : 227;
            $pdf->setPaper([0, 0, $width, 2000]);
        }

        return $pdf;
    }

    /**
     * Joins several fully rendered copies of the same bill into one HTML
     * document: the first copy keeps its `<head>` (and therefore every style
     * rule and `@page` size the layout sets), and each later copy
     * contributes only its `<body>` content after a hard page break. Merging
     * the rendered HTML rather than the finished PDFs keeps this free of a
     * PDF-merging dependency, and leaves each copy's own "Copy of Original"
     * stamp exactly as its view rendered it.
     *
     * @param  list<string>  $documents
     */
    private function stitchedCopies(array $documents): string
    {
        $first = array_shift($documents) ?? '';

        if ($documents === []) {
            return $first;
        }

        $extra = '';

        foreach ($documents as $document) {
            $extra .= '<div style="page-break-before: always;"></div>'.$this->bodyContent($document);
        }

        $closingBody = strripos($first, '</body>');

        return $closingBody === false
            ? $first.$extra
            : substr($first, 0, $closingBody).$extra.substr($first, $closingBody);
    }

    /**
     * Everything between `<body ...>` and `</body>` of a rendered document,
     * or the whole document when it has no body tag at all (nothing in this
     * app renders that way today, but a fragment must still print rather
     * than vanish).
     */
    private function bodyContent(string $document): string
    {
        $openTag = stripos($document, '<body');
        $closingBody = strripos($document, '</body>');

        if ($openTag === false || $closingBody === false) {
            return $document;
        }

        $bodyStart = strpos($document, '>', $openTag);

        if ($bodyStart === false || $bodyStart > $closingBody) {
            return $document;
        }

        return substr($document, $bodyStart + 1, $closingBody - $bodyStart - 1);
    }
}
