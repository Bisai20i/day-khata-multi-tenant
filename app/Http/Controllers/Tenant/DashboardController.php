<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenant\Reports\AccountingReportController;
use App\Models\Account;
use App\Models\AccountHead;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\JournalVoucherLine;
use App\Models\Notice;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Supplier;
use App\Support\Branches\BranchDashboardComparison;
use App\Support\Branches\BranchFilter;
use App\Support\Branches\BranchStock;
use App\Support\Inventory\StockCosting;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\Parties\CombinedParty;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every money figure on this page is an exact 2-decimal string produced by a
 * scaled-integer SQL SUM, and every ledger balance is boxed inside ONE
 * fiscal year.
 *
 * Both of those are fixes, not style. The KPIs used to be `(float) sum()`,
 * which on SQLite reads a decimal column back as a float; and cash in hand,
 * debtors and creditors were all-time cumulative, so the moment a tenant
 * closed its first year the new year's Opening Balance voucher restated the
 * same balances the old year's lines had already produced and every one of
 * those three doubled (audit P0-18).
 */
class DashboardController extends Controller
{
    /**
     * Name of the account subgroup that holds the bank ledgers (created by
     * the ensure_bank_accounts_subgroup_exists migration).
     */
    private const BANK_SUBGROUP = 'Bank Accounts';

    public function __construct(private readonly AccountingReportController $statements) {}

    /**
     * The dashboard is the landing page for EVERY user (ROUTE-MAP allowlist),
     * so it is not gated as a whole; instead each widget is computed and sent
     * only when the user holds the key that already guards the equivalent
     * page or report. A figure the user may not see never reaches the
     * browser, and its queries never run. Hiding it in Vue alone would still
     * leak it through the Inertia page JSON.
     *
     * Widget -> key (same key as the screen that shows that data elsewhere):
     * - kpis.customers, recentCustomers ........ customers.view
     * - kpis.suppliers ......................... suppliers.view
     * - kpis.items, expiringItemsCount ......... items.view (the items list
     *   already shows every item's expiry date)
     * - kpis.accounts, accountHeadBreakdown .... accounts.view
     * - kpis.sales, salesTrend, recentSales .... sales.view (all derivable
     *   from the sales list that key opens)
     * - kpis.purchases, purchaseTrend .......... purchases.view
     * - kpis.cashInHand, kpis.bankBalance ...... cash_bank_book.view
     * - kpis.profit (gross / net profit) ....... financial_statements.view
     *   (the income statement's key; omitted when there is no open fiscal
     *   year or the range lies outside it)
     * - kpis.stockValue ........................ stock_valuation.view
     * - kpis.debtors ........................... receivables_reports.view
     * - kpis.creditors ......................... payables_reports.view
     * - kpis.tax (weekly VAT summary) .......... tax_reports.view
     * - topItemsThisMonth, topCustomersThisMonth sales_reports.view (item-wise
     *   and customer-wise sales are sales reports, not the sales list)
     * - lowStockItems .......................... stock_reports.view (a reorder
     *   report: on-hand vs minimum across all items, the stock-summary data)
     * - notices, fiscalYear .................... everyone
     *
     * A missing widget is OMITTED from the props (never sent as zero, which
     * would read as a real balance). `kpis` itself is omitted when empty.
     * Owners hold every key their tenant is entitled to, so they see the
     * full page; a widget of a module the tenant is not entitled to is
     * hidden for the owner too, which is the Gate's module rule.
     *
     * Branches (plan 12, BR16): every transaction figure follows the
     * BranchFilter (explicit `branch` / `branches[]`, else the top-bar
     * switcher, else every branch the user may see), each on its own
     * predicate: the document's branch_id for sales and purchase figures
     * (applyToDocuments, which also covers the sale_lines join the access
     * scope does not reach), journal_voucher_lines.branch_id for the ledger
     * balances (applyToLines), and the covered branches' stores for stock
     * (storeIds / BranchStock, the stock reports' convention). Master data
     * (customer, supplier, item and account counts, recent customers, the
     * account-group breakdown, expiring items) is company-wide: none of it
     * belongs to a branch. `branchReport` is the filter control's prop and
     * `branchComparison` the per-branch widget; both are null for a tenant
     * that is not multi-branch, whose queries are then exactly as before.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Eager-load the role relation onto the same User instance that
        // HandleInertiaRequests shares as `auth.user`, so the page can
        // read `auth.user.role` without a separate prop.
        $user->loadMissing('role');

        $can = fn (string $key): bool => $user->can($key);

        $filter = BranchFilter::fromRequest($request);
        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();
        [$from, $to, $preset] = $this->resolveDateRange($request, $fiscalYear);
        $today = now()->toDateString();
        $weekAgo = now()->subWeek()->toDateString();

        $props = [
            'notices' => Notice::currentlyActive()->latest()->get(['id', 'title', 'body']),
            'fiscalYear' => $fiscalYear === null ? null : [
                'id' => $fiscalYear->id,
                'name' => $fiscalYear->name,
                'startDate' => $fiscalYear->start_date->toDateString(),
                'endDate' => $fiscalYear->end_date->toDateString(),
            ],
            'dateRange' => [
                'from' => $from,
                'to' => $to,
                'preset' => $preset,
            ],
        ];
        $kpis = [];

        if ($can('customers.view')) {
            $kpis['customers'] = [
                // The seeded walk-in row is a system placeholder, not a
                // customer the business has, so it never counts here.
                'total' => Customer::where('is_walk_in', false)->count(),
                'thisWeek' => Customer::where('is_walk_in', false)->where('created_at', '>=', now()->subWeek())->count(),
            ];
            $props['recentCustomers'] = $this->recentCustomers();
        }

        if ($can('suppliers.view')) {
            $kpis['suppliers'] = [
                'total' => Supplier::count(),
                'thisWeek' => Supplier::where('created_at', '>=', now()->subWeek())->count(),
            ];
        }

        if ($can('items.view')) {
            $kpis['items'] = [
                'total' => Item::count(),
                'thisWeek' => Item::where('created_at', '>=', now()->subWeek())->count(),
            ];
            $props['expiringItemsCount'] = Item::expiringSoon()->count();
        }

        if ($can('accounts.view')) {
            $kpis['accounts'] = ['total' => Account::count()];
            $props['accountHeadBreakdown'] = $this->accountHeadBreakdown();
        }

        if ($can('sales.view')) {
            $kpis['sales'] = [
                'today' => $this->documentTotals($filter, Sale::class, whereDate: $today),
                'thisWeek' => $this->documentTotals($filter, Sale::class, since: $weekAgo),
                'period' => $this->documentTotals($filter, Sale::class, from: $from, to: $to),
            ];
            $props['salesTrend'] = $this->dailyTotals($filter, Sale::class, 7, asOf: $to);
            $props['recentSales'] = $this->recentSales($filter);
        }

        if ($can('purchases.view')) {
            $kpis['purchases'] = [
                'today' => $this->documentTotals($filter, Purchase::class, whereDate: $today),
                'thisWeek' => $this->documentTotals($filter, Purchase::class, since: $weekAgo),
                'period' => $this->documentTotals($filter, Purchase::class, from: $from, to: $to),
            ];
            $props['purchaseTrend'] = $this->dailyTotals($filter, Purchase::class, 7, asOf: $to);
        }

        if ($can('cash_bank_book.view')) {
            $kpis['cashInHand'] = $this->accountBalance($filter, 'AS1', $fiscalYear)->toString();
        }

        if ($can('cash_bank_book.view')) {
            $kpis['bankBalance'] = $this->subgroupBalance($filter, self::BANK_SUBGROUP, $fiscalYear, creditNormal: false)->toString();
        }

        if ($can('financial_statements.view')) {
            $profit = $this->profitFigures($filter, $fiscalYear, $from, $to);

            if ($profit !== null) {
                $kpis['profit'] = $profit;
            }
        }

        if ($can('stock_valuation.view')) {
            $kpis['stockValue'] = $this->stockValue($filter, $today)->toString();
        }

        if ($can('receivables_reports.view')) {
            $kpis['debtors'] = $this->subgroupBalance($filter, 'Sundry Debtors', $fiscalYear, creditNormal: false, splitCombined: true)->toString();
        }

        if ($can('payables_reports.view')) {
            $kpis['creditors'] = $this->subgroupBalance($filter, 'Sundry Creditors', $fiscalYear, creditNormal: true, splitCombined: true)->toString();
        }

        if ($can('tax_reports.view')) {
            $weekSales = $this->activeDocuments($filter, Sale::class, since: $weekAgo);
            $weekTaxRow = $weekSales->selectRaw(
                'COALESCE(SUM('.$this->scaledMoney('taxable_amount').'), 0) as taxable_scaled, '
                .'COALESCE(SUM('.$this->scaledMoney('nontaxable_amount').'), 0) as nontaxable_scaled, '
                .'COALESCE(SUM('.$this->scaledMoney('vat_amount').'), 0) as vat_scaled'
            )->first();

            $periodSales = $this->activeDocuments($filter, Sale::class, from: $from, to: $to);
            $periodTaxRow = $periodSales->selectRaw(
                'COALESCE(SUM('.$this->scaledMoney('taxable_amount').'), 0) as taxable_scaled, '
                .'COALESCE(SUM('.$this->scaledMoney('nontaxable_amount').'), 0) as nontaxable_scaled, '
                .'COALESCE(SUM('.$this->scaledMoney('vat_amount').'), 0) as vat_scaled'
            )->first();

            $kpis['tax'] = [
                'thisWeek' => [
                    'taxable' => $this->fromScaled($weekTaxRow?->taxable_scaled)->toString(),
                    'nontaxable' => $this->fromScaled($weekTaxRow?->nontaxable_scaled)->toString(),
                    'vat' => $this->fromScaled($weekTaxRow?->vat_scaled)->toString(),
                ],
                'period' => [
                    'taxable' => $this->fromScaled($periodTaxRow?->taxable_scaled)->toString(),
                    'nontaxable' => $this->fromScaled($periodTaxRow?->nontaxable_scaled)->toString(),
                    'vat' => $this->fromScaled($periodTaxRow?->vat_scaled)->toString(),
                ],
            ];
        }

        if ($can('sales_reports.view')) {
            $props['topItemsThisMonth'] = $this->topItems($filter, $from, $to);
            $props['topCustomersThisMonth'] = $this->topCustomers($filter, $from, $to);
        }

        if ($can('stock_reports.view')) {
            $props['lowStockItems'] = $this->lowStockItems($filter);
        }

        if ($kpis !== []) {
            $props['kpis'] = $kpis;
        }

        // Null for a tenant that is not multi-branch, before any query runs.
        $props['branchReport'] = $filter->payload();
        $props['branchComparison'] = BranchDashboardComparison::build(
            $filter,
            $from,
            withSales: $can('sales.view'),
            withPurchases: $can('purchases.view'),
            canOpenReport: $filter->isActive() && $can('branches.report'),
        );

        return Inertia::render('Tenant/Dashboard', $props);
    }

    /**
     * Gross profit, net profit and the income / expense totals for the
     * dashboard's range, read from the income statement's own computation
     * (AccountingReportController::branchStatements(), which runs
     * incomeStatementData() and IncomeStatementStatement::build()), so the
     * dashboard can never disagree with the statement. The statement works
     * inside one fiscal year, so the range is clamped to the open year; a
     * range with no overlap, a malformed custom range or a year-less tenant
     * yields null and the widget is simply omitted. Net profit is negative
     * for a loss. Returns exact 2-decimal Money strings.
     *
     * @return array{grossProfit: string, netProfit: string, totalIncome: string, totalExpenses: string}|null
     */
    private function profitFigures(BranchFilter $filter, ?FiscalYear $fiscalYear, string $from, string $to): ?array
    {
        if ($fiscalYear === null) {
            return null;
        }

        $isoDate = '/^\d{4}-\d{2}-\d{2}$/';

        if (preg_match($isoDate, $from) !== 1 || preg_match($isoDate, $to) !== 1) {
            return null;
        }

        $from = max($from, $fiscalYear->start_date->toDateString());
        $to = min($to, $fiscalYear->end_date->toDateString());

        if ($from > $to) {
            return null;
        }

        try {
            $data = $this->statements->branchStatements(
                Request::create('/', 'GET', ['fiscal_year_id' => $fiscalYear->id, 'from' => $from, 'to' => $to]),
                $filter,
                byBranch: false,
            );
        } catch (ValidationException) {
            return null;
        }

        $income = $data['statement'] ?? null;

        if ($income === null) {
            return null;
        }

        return [
            'grossProfit' => $income['statement']['grossProfit'],
            'netProfit' => $income['statement']['netProfit'],
            'totalIncome' => $income['totalIncome'],
            'totalExpenses' => $income['totalExpenses'],
        ];
    }

    /**
     * Closing stock value as at $asOf, read through StockCosting, the single
     * place stock is valued (CONTRACTS C10), so the dashboard figure is the
     * same one the Balance Sheet and the year-end closing entry use. For a
     * dashboard covering only some branches it is those branches' stores,
     * valued exactly as the Stock Valuation report values them (BR15).
     */
    private function stockValue(BranchFilter $filter, string $asOf): Money
    {
        if ($filter->effectiveIds() === null) {
            return StockCosting::totalClosingValue($asOf);
        }

        return Money::sum(BranchStock::valuationRows($filter, $asOf, null)->map(fn (array $row): Money => $row['value']));
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveDateRange(Request $request, ?FiscalYear $fiscalYear): array
    {
        $preset = $request->string('preset')->trim()->toString();
        $from = $request->string('from')->trim()->toString();
        $to = $request->string('to')->trim()->toString();

        $today = now()->toDateString();

        if ($from !== '' && $to !== '') {
            return [$from, $to, 'custom'];
        }

        return match ($preset) {
            'today' => [$today, $today, 'today'],
            'this_week' => [now()->subDays(6)->toDateString(), $today, 'this_week'],
            'this_fiscal_year' => $fiscalYear !== null
                ? [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString(), 'this_fiscal_year']
                : [now()->startOfMonth()->toDateString(), $today, 'this_month'],
            default => [now()->startOfMonth()->toDateString(), $today, 'this_month'],
        };
    }

    /**
     * @return Collection<int, array{name: string, total: string}>
     */
    private function topItemsThisMonth(BranchFilter $filter): Collection
    {
        return $this->topItems($filter, now()->startOfMonth()->toDateString(), now()->toDateString());
    }

    /**
     * @return Collection<int, array{name: string, total: string}>
     */
    private function topItems(BranchFilter $filter, string $from, string $to): Collection
    {
        // sale_lines carries no access scope, so the sale's branch is applied
        // explicitly (BranchFilter::applyToDocuments covers a restricted user).
        return $filter->applyToDocuments(SaleLine::query(), 'sales.branch_id')
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->join('items', 'items.id', '=', 'sale_lines.item_id')
            ->where('sales.status', '!=', 'cancelled')
            ->whereDate('sales.date', '>=', $from)
            ->whereDate('sales.date', '<=', $to)
            ->groupBy('sale_lines.item_id', 'items.name')
            ->orderByDesc('total_scaled')
            ->selectRaw('items.name as name')
            ->selectRaw('sum('.$this->scaledMoney('sale_lines.line_total').') as total_scaled')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'total' => $this->fromScaled($row->total_scaled)->toString()]);
    }

    /**
     * @return Collection<int, array{name: string, total: string}>
     */
    private function topCustomersThisMonth(BranchFilter $filter): Collection
    {
        return $this->topCustomers($filter, now()->startOfMonth()->toDateString(), now()->toDateString());
    }

    /**
     * @return Collection<int, array{name: string, total: string}>
     */
    private function topCustomers(BranchFilter $filter, string $from, string $to): Collection
    {
        return $filter->applyToDocuments(Sale::query(), 'sales.branch_id')
            ->join('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sales.status', '!=', 'cancelled')
            ->whereDate('sales.date', '>=', $from)
            ->whereDate('sales.date', '<=', $to)
            ->groupBy('sales.customer_id', 'customers.name')
            ->orderByDesc('total_scaled')
            ->selectRaw('customers.name as name')
            ->selectRaw('sum('.$this->scaledMoney('sales.total').') as total_scaled')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'total' => $this->fromScaled($row->total_scaled)->toString()]);
    }

    /**
     * @return Collection<int, array{id: int, customer: ?string, date: string, total: string, paymentMode: string}>
     */
    private function recentSales(BranchFilter $filter): Collection
    {
        return $filter->applyToDocuments(Sale::with('customer:id,name'))
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->take(6)
            ->get()
            ->map(fn (Sale $sale) => [
                'id' => $sale->id,
                'customer' => $sale->customer?->name,
                'date' => $sale->date->format('M j, Y'),
                'total' => Money::of($sale->total)->toString(),
                'paymentMode' => $sale->payment_mode,
            ]);
    }

    /**
     * @return Collection<int, array{name: string, mobile: ?string, code: ?string, added: string}>
     */
    private function recentCustomers(): Collection
    {
        return Customer::with('account')->where('is_walk_in', false)->latest()->take(5)->get()->map(fn (Customer $customer) => [
            'name' => $customer->name,
            'mobile' => $customer->mobile_no,
            'code' => $customer->account?->code,
            'added' => $customer->created_at->diffForHumans(),
        ]);
    }

    /**
     * @return Collection<int, array{name: string, count: int}>
     */
    private function accountHeadBreakdown(): Collection
    {
        return AccountHead::all()->map(function (AccountHead $head) {
            $count = Account::where(function ($query) use ($head) {
                $query->whereHas('group', fn ($g) => $g->where('account_head_id', $head->id))
                    ->orWhereHas('subgroup.accountGroup', fn ($g) => $g->where('account_head_id', $head->id));
            })->count();

            return ['name' => $head->name, 'count' => $count];
        });
    }

    /**
     * Items at or below their reorder level, read through the same batch
     * stock query every list screen uses (CONTRACTS C10) rather than a
     * PHP-side sum over movements. Items with no min_stock set are not "low",
     * they simply have no reorder level.
     *
     * On-hand is the covered branches' stores (BranchFilter::storeIds(),
     * null for every store), against the item's company-wide reorder level:
     * items carry one min_stock, not one per branch.
     *
     * @return array<int, array{id: int, name: string, unit: string, stock: string, minStock: string}>
     */
    private function lowStockItems(BranchFilter $filter): array
    {
        $items = Item::query()
            ->where('is_stockable', true)
            ->whereNotNull('min_stock')
            ->where('min_stock', '>', 0)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'min_stock']);

        if ($items->isEmpty()) {
            return [];
        }

        $stock = Item::currentStockByItem($items->modelKeys(), $filter->storeIds());

        return $items
            ->map(function (Item $item) use ($stock) {
                $onHand = $stock[$item->getKey()] ?? Quantity::zero();
                $minimum = Quantity::of($item->min_stock);

                if ($onHand->isGreaterThan($minimum)) {
                    return null;
                }

                return [
                    'id' => $item->getKey(),
                    'name' => $item->name,
                    'unit' => $item->unit,
                    'stock' => $onHand->toString(),
                    'minStock' => $minimum->toString(),
                ];
            })
            ->filter()
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * @param  class-string<Sale>|class-string<Purchase>  $modelClass
     * @return array{count: int, total: string}
     */
    private function documentTotals(
        BranchFilter $filter,
        string $modelClass,
        ?string $whereDate = null,
        ?string $since = null,
        ?string $from = null,
        ?string $to = null,
    ): array {
        $query = $this->activeDocuments($filter, $modelClass, $whereDate, $since, $from, $to);

        $row = (clone $query)->selectRaw(
            'COUNT(*) as count_val, COALESCE(SUM('.$this->scaledMoney('total').'), 0) as total_scaled'
        )->first();

        return [
            'count' => (int) ($row?->count_val ?? 0),
            'total' => $this->fromScaled($row?->total_scaled ?? 0)->toString(),
        ];
    }

    /**
     * Non-cancelled documents, narrowed to the covered branches on the
     * document's own branch_id (no predicate when the filter narrows
     * nothing).
     *
     * @param  class-string<Sale>|class-string<Purchase>  $modelClass
     * @return Builder<Sale|Purchase>
     */
    private function activeDocuments(
        BranchFilter $filter,
        string $modelClass,
        ?string $whereDate = null,
        ?string $since = null,
        ?string $from = null,
        ?string $to = null,
    ) {
        return $filter->applyToDocuments($modelClass::query())
            ->where('status', '!=', 'cancelled')
            ->when($whereDate !== null, fn ($query) => $query->whereDate('date', $whereDate))
            ->when($since !== null, fn ($query) => $query->whereDate('date', '>=', $since))
            ->when($from !== null, fn ($query) => $query->whereDate('date', '>=', $from))
            ->when($to !== null, fn ($query) => $query->whereDate('date', '<=', $to));
    }

    /**
     * Net balance of a single ledger account within one fiscal year - never
     * all-time. See the class docblock for the double-counting this fixes.
     */
    private function accountBalance(BranchFilter $filter, string $code, ?FiscalYear $fiscalYear): Money
    {
        if ($fiscalYear === null) {
            return Money::zero();
        }

        return $this->ledgerNet(
            $filter,
            JournalVoucherLine::query()->whereHas('account', fn ($query) => $query->where('code', $code)),
            $fiscalYear,
        );
    }

    /**
     * Net balance across every ledger account filed under a given account
     * subgroup (for example every customer's own account under "Sundry
     * Debtors"), within one fiscal year. $creditNormal flips the sign for
     * liability-side subgroups, where a credit balance is the normal,
     * positive-looking one.
     */
    private function subgroupBalance(BranchFilter $filter, string $subgroupName, ?FiscalYear $fiscalYear, bool $creditNormal, bool $splitCombined = false): Money
    {
        if ($fiscalYear === null) {
            return Money::zero();
        }

        // Combined (customer + supplier) accounts are placed by the sign of
        // their own net, not by subgroup: they leave the subgroup sum and
        // each one is added back to the side its net falls on. With none
        // flagged this is exactly the plain subgroup sum.
        $combinedIds = $splitCombined ? CombinedParty::combinedAccountIds() : [];

        $net = $this->ledgerNet(
            $filter,
            JournalVoucherLine::query()
                ->whereHas('account.subgroup', fn ($query) => $query->where('name', $subgroupName))
                ->when($combinedIds !== [], fn ($query) => $query->whereNotIn('account_id', $combinedIds)),
            $fiscalYear,
        );
        $balance = $creditNormal ? $net->negated() : $net;

        foreach ($this->combinedNets($filter, $fiscalYear, $combinedIds) as $combinedNet) {
            $onThisSide = $creditNormal ? $combinedNet->negated() : $combinedNet;

            if ($onThisSide->isPositive()) {
                $balance = $balance->plus($onThisSide);
            }
        }

        return $balance;
    }

    /**
     * Net (debit - credit) per combined account for one fiscal year, under
     * the same branch narrowing as ledgerNet().
     *
     * @param  list<int>  $combinedIds
     * @return array<int, Money>
     */
    private function combinedNets(BranchFilter $filter, FiscalYear $fiscalYear, array $combinedIds): array
    {
        if ($combinedIds === []) {
            return [];
        }

        $rows = $filter->applyToLines(JournalVoucherLine::query()->whereIn('account_id', $combinedIds))
            ->whereHas('journalVoucher', fn ($voucher) => $voucher->where('fiscal_year_id', $fiscalYear->id))
            ->groupBy('account_id')
            ->selectRaw(
                'account_id, COALESCE(SUM('.$this->scaledMoney('debit').'), 0) - COALESCE(SUM('.$this->scaledMoney('credit').'), 0) as net_scaled'
            )
            ->pluck('net_scaled', 'account_id');

        return $rows->map(fn ($scaled): Money => $this->fromScaled($scaled))->all();
    }

    /**
     * The branch predicate goes straight onto the lines table (plan 12,
     * section 8); BranchAccessScope already limits a restricted user's lines
     * to their branches, so lineBranchIds() only ever narrows further.
     *
     * @param  Builder<JournalVoucherLine>  $query
     */
    private function ledgerNet(BranchFilter $filter, $query, FiscalYear $fiscalYear): Money
    {
        $netScaled = $filter->applyToLines($query)
            ->whereHas('journalVoucher', fn ($voucher) => $voucher->where('fiscal_year_id', $fiscalYear->id))
            ->selectRaw(
                'COALESCE(SUM('.$this->scaledMoney('debit').'), 0) - COALESCE(SUM('.$this->scaledMoney('credit').'), 0) as net_scaled'
            )
            ->value('net_scaled');

        return $this->fromScaled($netScaled);
    }

    /**
     * One row per day for the last $days days ending at $asOf (oldest first), summing
     * `total` for non-cancelled records dated that day in a single grouped query.
     *
     * @param  class-string<Sale>|class-string<Purchase>  $modelClass
     * @return array<int, array{date: string, total: string}>
     */
    private function dailyTotals(BranchFilter $filter, string $modelClass, int $days = 7, ?string $asOf = null): array
    {
        $baseDate = $asOf !== null ? Carbon::parse($asOf) : now();

        $dates = collect(range($days - 1, 0))
            ->map(fn (int $offset) => (clone $baseDate)->subDays($offset)->toDateString())
            ->values();

        $startDate = $dates->first();
        $endDate = $dates->last();

        $totalsByDate = $this->activeDocuments($filter, $modelClass, from: $startDate, to: $endDate)
            ->groupBy('date')
            ->selectRaw('date, COALESCE(SUM('.$this->scaledMoney('total').'), 0) as total_scaled')
            ->pluck('total_scaled', 'date');

        return $dates->map(function (string $date) use ($totalsByDate) {
            $scaled = $totalsByDate->get($date);

            return [
                'date' => $date,
                'total' => $this->fromScaled($scaled)->toString(),
            ];
        })->all();
    }

    /**
     * @param  BuilderContract|\Illuminate\Database\Eloquent\Builder<*>  $query
     */
    private function sumColumn($query, string $column): Money
    {
        return $this->fromScaled(
            (clone $query)->selectRaw('COALESCE(SUM('.$this->scaledMoney($column).'), 0) as total_scaled')->value('total_scaled')
        );
    }

    /**
     * A money column as a scaled integer. SQLite gives a decimal column REAL
     * affinity, so a plain SUM() there is a float sum with the rounding error
     * this whole phase exists to remove; multiplying by 100 and casting makes
     * the sum exact on SQLite and MySQL alike.
     */
    private function scaledMoney(string $column): string
    {
        $cast = JournalVoucherLine::query()->getConnection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';

        return "CAST(ROUND({$column} * 100) AS {$cast})";
    }

    private function fromScaled(int|float|string|null $scaled): Money
    {
        return Money::of(
            BigDecimal::of((int) ($scaled ?? 0))->dividedBy(100, 2, RoundingMode::Unnecessary)
        );
    }
}
