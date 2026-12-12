<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Enums\FiscalYearStatus;
use App\Enums\StockMovementType;
use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToBranch;
use App\Support\Billing\DocumentCalculator;
use App\Support\Billing\DocumentTotals;
use App\Support\Billing\RoundOffPosting;
use App\Support\Branches\BranchContext;
use App\Support\Branches\DocumentBranch;
use App\Support\ClosedFiscalYearGuard;
use App\Support\Inventory\PerpetualStockGuard;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\NepaliCalendar;
use App\Support\SettlementNarration;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A purchase posts only the money side to the ledger (via JournalVoucher::
 * post()) - it never posts an inventory-asset/COGS line. Legacy day_khata
 * runs periodic, not perpetual, inventory accounting (confirmed via an
 * explicit docblock in the legacy StockAdjustmentController), so quantity
 * tracking lives entirely in ItemStockMovement, decoupled from the ledger.
 *
 * Stock/service/capital purchases are NOT modeled as separate flows here
 * (unlike the legacy app) - every purchase line just debits
 * item.account_id (falling back to the seeded "Purchases Account", EXE8),
 * and only items with is_stockable=true get a stock movement. A "capital"
 * purchase is simply an item whose account_id points at a Fixed Asset
 * account; a "service" purchase is an item with is_stockable=false.
 *
 * Every rupee on a purchase now comes out of App\Support\Billing\
 * DocumentCalculator, the one calculator sales, purchases, quotations and the
 * browser preview share. This class no longer does arithmetic of its own: it
 * decides which accounts the calculated amounts land on, and it records what
 * each line cost per base unit so stock valuation has a truthful basis
 * (CONTRACTS C3, C10; audit P0-1, P0-4, P0-17).
 *
 * The one exception to "money side only" is a perpetual line (a raw material
 * or finished good, manufacturing contract MC8): it debits the class's
 * inventory account (AS12 / AS14) instead of item.account_id, and its stock
 * movement carries that same net value as `cost_value`. It rides in the same
 * voucher as the trading lines, so cancel() reverses it with everything else.
 */
#[Fillable([
    'supplier_id', 'store_id', 'journal_voucher_id', 'fiscal_year_id', 'purchase_number', 'bill_number', 'bill_number_key', 'pan_number',
    'chalani_number', 'date', 'payment_mode', 'bank_account_id', 'discount', 'discount_type', 'taxable_amount',
    'nontaxable_amount', 'vat_rate', 'force_non_taxable', 'vat_amount', 'total', 'round_off', 'cash_amount',
    'bank_amount', 'tds_account_id', 'tds_rate', 'tds_amount', 'narration', 'status',
    'created_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'reversal_journal_voucher_id', 'branch_id',
    'project_id', 'edited_at', 'edited_by', 'edit_count',
])]
class Purchase extends Model
{
    use BelongsToBranch;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
            'edited_at' => 'datetime',
            'edit_count' => 'integer',
            'discount' => Decimal::class.':2',
            'taxable_amount' => Decimal::class.':2',
            'nontaxable_amount' => Decimal::class.':2',
            'vat_rate' => Decimal::class.':2',
            'force_non_taxable' => 'boolean',
            'vat_amount' => Decimal::class.':2',
            'total' => Decimal::class.':2',
            'round_off' => Decimal::class.':2',
            'cash_amount' => Decimal::class.':2',
            'bank_amount' => Decimal::class.':2',
            'tds_rate' => Decimal::class.':2',
            'tds_amount' => Decimal::class.':2',
            'branch_id' => 'integer',
            'project_id' => 'integer',
        ];
    }

    /**
     * The project (cost centre) every ledger line of this bill is tagged with.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function journalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class);
    }

    /**
     * The mirrored voucher a cancellation posted, if this purchase was
     * cancelled - see cancel().
     *
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function reversalJournalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'reversal_journal_voucher_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function tdsAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'tds_account_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Who last edited this bill - see amend().
     *
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /**
     * @return HasMany<PurchaseLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class);
    }

    /**
     * @return HasMany<PurchaseReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * What is still owed to the supplier on this bill, to the paisa.
     *
     * total
     *   - TDS withheld (never payable to the supplier, it goes to the IRD)
     *   - whatever was settled in cash/bank at posting time
     *   - every POSTED return, net of the TDS share that return gave back
     *   + any refund the supplier actually paid us against such a return
     *     (the cash came back, so the bill is owed in full again)
     *   - every allocation of a payment that has not been cancelled.
     *
     * Only `posted` returns count: a return sitting in any other state has no
     * money effect at all, which is precisely the bug the audit found lowering
     * a supplier's balance by a rejected request (P0-13).
     */
    public function outstandingAmount(): Money
    {
        return static::outstandingAmounts(new EloquentCollection([$this]))[$this->id];
    }

    /**
     * outstandingAmount() for many bills in two queries in total, not two per
     * bill: the payments page listed every posted purchase and asked each one
     * separately (flags G-17). Same rule as always: the amount due after TDS,
     * less what was paid at posting, less the supplier credit of each live
     * return that has not been refunded in cash, less live payment
     * allocations.
     *
     * @param  EloquentCollection<int, static>  $purchases
     * @return array<int, Money>
     */
    public static function outstandingAmounts(EloquentCollection $purchases): array
    {
        $ids = $purchases->modelKeys();

        if ($ids === []) {
            return [];
        }

        $returnCredits = BranchContext::unrestricted(fn () => PurchaseReturn::query()
            ->whereIn('purchase_id', $ids)
            ->where('status', 'posted')
            ->whereNull('refund_journal_voucher_id')
            ->get(['id', 'purchase_id', 'total', 'tds_amount']))
            ->groupBy('purchase_id')
            ->map(fn ($returns) => Money::sum($returns->map(fn (PurchaseReturn $return): Money => $return->supplierCredit())));

        // Outside the branch access scope (plan 12, section 5.7, BR07): a
        // payment made from another branch still settles this bill, and a
        // restricted user's view must not inflate what is due on it.
        $allocated = BranchContext::unrestricted(fn () => PaymentAllocation::query()
            ->whereIn('purchase_id', $ids)
            ->whereHas('payment', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->get(['purchase_id', 'amount']))
            ->groupBy('purchase_id')
            ->map(fn ($allocations) => Money::sum($allocations->map(fn (PaymentAllocation $allocation): Money => Money::of($allocation->amount))));

        $outstanding = [];

        foreach ($purchases as $purchase) {
            $outstanding[$purchase->id] = Money::of($purchase->total)
                ->minus(Money::of($purchase->tds_amount ?? '0'))
                ->minus($purchase->settledAtPosting())
                ->minus($returnCredits->get($purchase->id) ?? Money::zero())
                ->minus($allocated->get($purchase->id) ?? Money::zero());
        }

        return $outstanding;
    }

    /**
     * The cash and bank actually handed over when the bill was entered.
     *
     * Bills posted before this class started writing both columns for every
     * payment mode left them null and settled the whole amount due, so those
     * rows are read back from `payment_mode` instead.
     */
    public function settledAtPosting(): Money
    {
        $cash = Money::ofNullable($this->cash_amount);
        $bank = Money::ofNullable($this->bank_amount);

        if ($cash !== null || $bank !== null) {
            return ($cash ?? Money::zero())->plus($bank ?? Money::zero());
        }

        if ($this->payment_mode === 'cash' || $this->payment_mode === 'bank') {
            return Money::of($this->total)->minus(Money::of($this->tds_amount ?? '0'));
        }

        return Money::zero();
    }

    /**
     * The rupees the header discount actually removed, for display on the PDF
     * (the `discount` column alone is meaningless without `discount_type`).
     *
     * Derived from the lines rather than recomputed from the percentage: every
     * line stores what it was worth before (`line_total`) and after
     * (`net_value`) its share of the header discount, so the difference is the
     * discount exactly as booked, with no second rounding.
     */
    public function discountAmount(): Money
    {
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();

        $gross = Money::sum($lines->map(fn (PurchaseLine $line): Money => Money::of($line->line_total)));
        $net = Money::sum($lines->map(
            fn (PurchaseLine $line): Money => Money::of($line->net_value ?? $line->line_total)
        ));

        return $gross->minus($net);
    }

    /**
     * Builds and posts the purchase's JournalVoucher, then creates the
     * Purchase + PurchaseLine rows and (for stockable items) records a
     * stock movement per line.
     *
     * $data['fiscal_year_id']/['reason'] target a specific, non-current
     * fiscal year for a correction posting - see ClosedFiscalYearGuard's
     * docblock and the locked design decision in plans/invoicing-settings-
     * sale-purchase-ux.md. Omitted, this defaults to FiscalYear::current()
     * exactly as before.
     *
     * @param  array{supplier_id: int, bill_number?: string, pan_number?: string, chalani_number?: string|null, date: string, payment_mode: string, bank_account_id?: int, store_id?: int|null, branch_id?: int|null, discount?: mixed, discount_type?: string, vat_rate?: mixed, force_non_taxable?: bool, cash_amount?: mixed, bank_amount?: mixed, tds_account_id?: int, tds_rate?: mixed, tds_amount?: mixed, round_off?: mixed, expected_total?: string|null, narration?: string, fiscal_year_id?: int, reason?: string|null, project_id?: int|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: mixed, bonus_quantity?: mixed, rate: mixed, discount?: mixed, discount_type?: string, note?: string|null}>  $lines
     */
    public static function post(array $data, array $lines, User $actor): self
    {
        return DB::transaction(function () use ($data, $lines, $actor) {
            $targetFiscalYear = isset($data['fiscal_year_id'])
                ? FiscalYear::findOrFail($data['fiscal_year_id'])
                : FiscalYear::current();
            $reason = $data['reason'] ?? null;
            $isCorrection = $targetFiscalYear->id !== FiscalYear::current()->id;

            ClosedFiscalYearGuard::ensurePostable($targetFiscalYear, $reason);

            // fiscal_year.edit, not the owner-only close_archive key: posting
            // a correction is day-to-day bookkeeping a trusted accountant
            // role may be granted, reopening the year is not.
            if ($isCorrection && ! $actor->can('fiscal_year.edit')) {
                throw new AuthorizationException('You do not have permission to post into a reopened fiscal year.');
            }

            // The supplier row is held for the rest of the transaction so two
            // clerks entering the same supplier bill at the same moment
            // serialise here instead of racing past the duplicate check below.
            $supplier = Supplier::whereKey($data['supplier_id'])->lockForUpdate()->firstOrFail();
            $billNumber = static::normalisedBillNumber($data['bill_number'] ?? null);
            static::assertBillNumberUnused($supplier, $billNumber, $targetFiscalYear->id);

            static::lockStockItems($lines);

            $purchase = static::record($data, $lines, $actor, $supplier, $targetFiscalYear, $reason, $billNumber);

            if ($isCorrection) {
                ClosedFiscalYearGuard::logCorrection($targetFiscalYear, $reason, "Purchase #{$purchase->id} from {$supplier->name}");
            }

            return $purchase;
        });
    }

    /**
     * Why this bill cannot be edited right now, in plain English; empty when
     * it can. Shared by the edit form (which refuses to open) and amend()
     * (which re-checks under its locks).
     *
     * A superset of cancel()'s blockers, because an edit starts with exactly
     * what a cancellation does - reverse the voucher, take the stock back
     * out - and then adds: the bill's fiscal year must still be the open one
     * (JournalVoucher::reverse() refuses any other, so this only says so up
     * front), and returns against the bill block even when cancelled, since
     * their lines still point at the bill's original lines, which an edit
     * replaces.
     *
     * Read outside the branch access scope (plan 12, section 5.7), exactly as
     * cancel() reads its blockers.
     *
     * @return list<string>
     */
    public function editBlockers(): array
    {
        $blockers = $this->documentEditBlockers();

        if ($blockers !== []) {
            return $blockers;
        }

        try {
            static::assertStockRemovable(
                static::liveStockMovements($this->lines()->orderBy('id')->pluck('id')),
                'edit',
            );
        } catch (InvalidArgumentException $e) {
            $blockers[] = $e->getMessage();
        }

        return $blockers;
    }

    /**
     * Edits a posted bill by reverse and repost, keeping its purchase number.
     *
     * One transaction: the old voucher is reversed through
     * JournalVoucher::reverse() (a Reversal dated today, exactly like a
     * cancellation), the stock the old lines brought in is flagged cancelled
     * as cancel() does, the old lines are replaced, and a new Purchase
     * voucher is posted for the edited content through the very path post()
     * uses (record()). The row keeps its id, purchase_number, created_by and
     * created_at; it gets the new voucher, amounts, lines and the edit trail.
     * The superseded voucher and its Reversal both stay in the ledger.
     *
     * The bill stays in its own fiscal year (the open one, or the blockers
     * refuse): `fiscal_year_id` / `reason` in $data are ignored, an edit is
     * never a correction posting into a reopened year.
     *
     * Lock order: the old and new supplier rows (ascending id), then this
     * purchase, then every stockable item involved (ascending id), then the
     * voucher and fiscal year inside reverse() and post() - the supplier
     * before its bills as in Payment::post(), the purchase before its items as
     * in cancel().
     *
     * @param  array<string, mixed>  $data  the same shape post() takes
     * @param  array<int, array<string, mixed>>  $lines  the same shape post() takes
     */
    public function amend(array $data, array $lines, User $actor): self
    {
        $data = Arr::except($data, ['fiscal_year_id', 'reason']);

        return DB::transaction(function () use ($data, $lines, $actor) {
            $previousSupplierId = (int) static::whereKey($this->getKey())->value('supplier_id');
            $newSupplierId = (int) $data['supplier_id'];

            $suppliers = Supplier::query()
                ->whereIn('id', array_values(array_unique([$previousSupplierId, $newSupplierId])))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var self $purchase */
            $purchase = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            // Another edit moved the bill to a supplier this transaction did
            // not lock between the read above and the lock just taken.
            if ((int) $purchase->supplier_id !== $previousSupplierId) {
                throw new InvalidArgumentException('This purchase was changed while you were editing it. Reload it and try again.');
            }

            $supplier = $suppliers->get($newSupplierId)
                ?? throw new InvalidArgumentException('The selected supplier no longer exists.');

            $blockers = $purchase->documentEditBlockers();

            if ($blockers !== []) {
                throw new InvalidArgumentException(implode(' ', $blockers));
            }

            // The new date must be in the current month too, for the same
            // reason documentEditBlockers() refuses an earlier-month bill.
            if (isset($data['date']) && ! NepaliCalendar::isCurrentBsMonth($data['date'])) {
                throw new InvalidArgumentException('An edited purchase must be dated in the current month. To change an earlier month, record a purchase return instead.');
            }

            // Stale-form guard: the form carries the edit_count it was
            // opened at, so a second user's older form cannot silently
            // overwrite an edit saved after it was opened. Checked on the
            // locked row, before anything is reversed.
            if (array_key_exists('edit_count', $data) && (int) $data['edit_count'] !== (int) $purchase->edit_count) {
                throw new InvalidArgumentException('This bill was changed by someone else after you opened it. Reload the page and try again.');
            }

            // An issued bill keeps its branch; record() files the edit under
            // the bill's own branch and lets the store change only within it.
            $requestedBranchId = $data['branch_id'] ?? null;

            if ($requestedBranchId !== null && $requestedBranchId !== '' && (int) $requestedBranchId !== (int) $purchase->branch_id) {
                throw new InvalidArgumentException('An issued bill keeps its branch.');
            }

            $data['branch_id'] = $purchase->branch_id;

            $lineIds = $purchase->lines()->orderBy('id')->pluck('id');
            $movements = static::liveStockMovements($lineIds);

            // Old and new stockable items in ONE ascending-id lock, so the
            // order holds across both sets; assertStockRemovable() and the
            // stock-movement inserts below only re-lock rows already held.
            Item::lockForStockOut([
                ...$movements->pluck('item_id')->all(),
                ...Item::query()
                    ->whereIn('id', array_column($lines, 'item_id'))
                    ->where('is_stockable', true)
                    ->pluck('id')
                    ->all(),
            ]);

            static::assertStockRemovable($movements, 'edit');

            $billNumber = static::normalisedBillNumber($data['bill_number'] ?? null);
            static::assertBillNumberUnused($supplier, $billNumber, (int) $purchase->fiscal_year_id, $purchase->id);

            $fiscalYear = FiscalYear::query()->whereKey($purchase->fiscal_year_id)->firstOrFail();
            $oldVoucher = BranchContext::unrestricted(fn () => $purchase->journalVoucher()->firstOrFail());

            // Legacy rows posted before purchase_number was stored keep the
            // number their voucher printed under, so the bill still carries
            // the number it was first issued with.
            if ($purchase->purchase_number === null) {
                $purchase->purchase_number = $oldVoucher->printedNumber((string) CompanySetting::current()->purchase_prefix);
            }

            // Same reversal a cancellation posts (CONTRACTS C4): it stays in
            // the original's branch and checks the actor may post there.
            JournalVoucher::reverse($oldVoucher, $actor, "Edit of purchase {$purchase->purchase_number}");

            ItemStockMovement::whereIn('id', $movements->pluck('id'))->update(['cancelled' => true]);

            // The old lines are deleted, not kept: every reader of a bill's
            // lines (discountAmount(), the VAT book, the item-wise report, the
            // return form, print) reads them all, so kept lines would count
            // twice. Their stock movements stay, flagged cancelled above,
            // which every stock read excludes. documentEditBlockers() has
            // already refused a bill any return line still points at.
            PurchaseLine::whereIn('id', $lineIds)->delete();

            $purchase = static::record($data, $lines, $actor, $supplier, $fiscalYear, null, $billNumber, $purchase);
            $purchase->unsetRelations();

            $this->setRawAttributes($purchase->getAttributes(), true);
            $this->unsetRelations();

            return $purchase;
        });
    }

    /**
     * Everything that refuses an edit except the stock check (which needs
     * the item locks amend() takes). See editBlockers().
     *
     * @return list<string>
     */
    private function documentEditBlockers(): array
    {
        if ($this->status === 'cancelled') {
            return ['This purchase has been cancelled and can no longer be edited.'];
        }

        if ($this->journal_voucher_id === null) {
            return ['This purchase has no posted voucher, so it cannot be edited.'];
        }

        $blockers = [];

        $fiscalYear = $this->fiscal_year_id === null ? null : FiscalYear::query()->find($this->fiscal_year_id);

        if ($fiscalYear === null || $fiscalYear->status !== FiscalYearStatus::Open) {
            $name = $fiscalYear === null ? '' : " {$fiscalYear->name}";
            $blockers[] = "This purchase belongs to closed fiscal year{$name}. Record a purchase return in the current year instead.";
        }

        // The reversal is dated today and the repost keeps the bill's date,
        // so a bill from an earlier month would leave the VAT month it was
        // filed in unreconciled. Corrected with a return.
        if ($this->date !== null && ! NepaliCalendar::isCurrentBsMonth($this->date)) {
            $blockers[] = 'This purchase is dated in an earlier month, and editing it would change a month that may already be filed. Record a purchase return instead.';
        }

        $lineIds = $this->lines()->orderBy('id')->pluck('id');

        $hasLiveReturn = BranchContext::unrestricted(fn () => PurchaseReturn::query()
            ->where('purchase_id', $this->id)
            ->where('status', '!=', 'cancelled')
            ->exists()
            || PurchaseReturnLine::whereIn('purchase_line_id', $lineIds)
                ->whereHas('purchaseReturn', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists());

        if ($hasLiveReturn) {
            $blockers[] = 'Cannot edit a purchase that has returns against it. Cancel the returns first.';
        } elseif (BranchContext::unrestricted(fn () => PurchaseReturnLine::whereIn('purchase_line_id', $lineIds)->exists())) {
            $blockers[] = 'Cannot edit a purchase that has cancelled returns recorded against it. '
                .'Cancel the purchase and enter it again instead.';
        }

        if (BranchContext::unrestricted(fn () => $this->paymentAllocations()
            ->whereHas('payment', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->exists())) {
            $blockers[] = 'Cannot edit a purchase that has a payment made against it. Cancel the payment first.';
        }

        return $blockers;
    }

    /**
     * The voucher, the purchase row and its lines and stock movements, for
     * a new bill ($existing null, from post()) or an edited one (from
     * amend(), after the old voucher, lines and movements are undone). The
     * caller has already locked the supplier and the stockable items and
     * checked the bill number.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function record(
        array $data,
        array $lines,
        User $actor,
        Supplier $supplier,
        FiscalYear $targetFiscalYear,
        ?string $reason,
        ?string $billNumber,
        ?self $existing = null,
    ): self {
        $company = CompanySetting::current();
        // Branch and store together (plan 12, I5/I6): the requested
        // branch, else the store's, else the actor's posting branch; the
        // store defaults inside that branch. The voucher below and the
        // row are filed under this same branch. An edited bill stays in its
        // own branch (a different one is refused); its store may change only
        // to another store of that branch, and an absent store keeps its own.
        $placement = $existing !== null
            ? DocumentBranch::inherited(
                $actor,
                (int) $existing->branch_id,
                $existing->store_id !== null ? (int) $existing->store_id : null,
                $data['branch_id'] ?? null,
                $data['store_id'] ?? null,
            )
            : DocumentBranch::forStoreDocument($actor, $data['branch_id'] ?? null, $data['store_id'] ?? null, $company);
        $storeId = $placement->requireStoreId();

        /** @var list<array{item: Item, item_unit_id: int|null, bonus_quantity: Quantity, note: string|null}> $context */
        $context = [];
        $calculatorLines = [];

        foreach ($lines as $line) {
            $item = Item::with('units')->findOrFail($line['item_id']);

            // A perpetual line debits the inventory account, so it must
            // also bring the stock in; a non-stockable one would leave
            // value in AS12 / AS14 with no quantity behind it (MC1).
            if ($item->isPerpetual() && ! $item->is_stockable) {
                throw new InvalidArgumentException("\"{$item->name}\" is a {$item->inventory_class->label()} item and must be stockable.");
            }

            [$itemUnitId, $conversionFactor] = static::resolveItemUnit($item, $line['item_unit_id'] ?? null);

            $context[] = [
                'item' => $item,
                'item_unit_id' => $itemUnitId,
                // Bonus / free quantity (item 3): extra units the
                // supplier hands over at no charge. Never seen by
                // DocumentCalculator - the money side is unaffected -
                // only added to the stock movement's quantity below, so
                // the average cost per base unit falls exactly as it
                // should for more units at the same rupees.
                'bonus_quantity' => Quantity::ofNullable($line['bonus_quantity'] ?? null) ?? Quantity::zero(),
                'note' => $line['note'] ?? null,
            ];
            $calculatorLines[] = [
                'quantity' => $line['quantity'],
                'rate' => $line['rate'],
                'discount' => $line['discount'] ?? '0',
                'discount_type' => $line['discount_type'] ?? 'flat',
                'vatable' => $item->is_vatable,
                'conversion_factor' => $conversionFactor,
            ];
        }

        // PAN / non-VAT purchase mode (item 2): every line lands in the
        // exempt column of the Purchase VAT book, exactly like a PAN
        // sale. Defaults from the supplier's own is_vat_registered flag
        // when the form does not say otherwise, so a purchase against an
        // unregistered supplier opens already in this mode.
        $forceNonTaxable = array_key_exists('force_non_taxable', $data)
            ? (bool) $data['force_non_taxable']
            : ! $supplier->is_vat_registered;

        // Signed Round Off (+ adds to the bill, - reduces it). Zero unless the
        // tenant has switched the feature on - decided here, on the server.
        $roundOff = $company->effectiveRoundOff($data['round_off'] ?? null);

        $totals = DocumentCalculator::calculate($calculatorLines, [
            'vat_rate' => $data['vat_rate'] ?? $company->default_vat_rate ?? '13',
            'discount' => $data['discount'] ?? '0',
            'discount_type' => $data['discount_type'] ?? 'flat',
            'force_non_taxable' => $forceNonTaxable,
            // TDS (item 1): a rate takes precedence over a typed amount
            // and is resolved below, once the taxable/non-taxable base is
            // known - DocumentCalculator itself only ever takes an
            // amount, never a rate (CONTRACTS C3).
            'tds_amount' => '0',
            'round_off' => $roundOff,
            'expected_total' => $data['expected_total'] ?? null,
        ]);

        $tdsAmount = static::resolveTdsAmount($data, $totals->taxableAmount->plus($totals->nontaxableAmount));

        if (! $tdsAmount->isEqualTo(Money::zero())) {
            // Re-run with the resolved TDS amount so settlement_due comes
            // back correct. Nothing else about the bill depends on TDS
            // (taxable/nontaxable/vat/total are all already final), so
            // this second pass cannot disagree with the first on
            // anything but tds_amount/settlement_due.
            $totals = DocumentCalculator::calculate($calculatorLines, [
                'vat_rate' => $totals->vatRate,
                'discount' => $data['discount'] ?? '0',
                'discount_type' => $data['discount_type'] ?? 'flat',
                'force_non_taxable' => $forceNonTaxable,
                'tds_amount' => $tdsAmount->toString(),
                'round_off' => $roundOff,
                'expected_total' => $data['expected_total'] ?? null,
            ]);
        }

        $netValues = static::lineNetValues($totals);
        $vatShares = static::sharesOf($totals->vatAmount, array_map(
            static fn (int $index): Money => $totals->lines[$index]->vatable ? $netValues[$index] : Money::zero(),
            array_keys($netValues)
        ));
        $tdsShares = static::sharesOf($totals->tdsAmount, $netValues);
        // The bill's Round Off, split across its lines by net value and stored
        // per line so a linked return can give back exactly its share of it.
        $roundOffShares = static::sharesOf($totals->roundOff, $netValues);

        // A raw material or finished good is perpetual (manufacturing
        // contract MC8): its line debits the class's inventory account
        // (AS12 / AS14) instead of item.account_id / EXE8, so the value
        // sits on the balance sheet from the moment it arrives. Trading
        // lines are untouched, and a mixed bill still posts one voucher.
        $fallbackAccountId = Account::where('code', 'EXE8')->firstOrFail()->id;
        $accountIds = array_map(
            static fn (array $line): int => $line['item']->isPerpetual()
                ? $line['item']->inventoryAccountId()
                : ($line['item']->account_id ?? $fallbackAccountId),
            $context
        );

        $voucherLines = static::expenseVoucherLines($accountIds, $netValues);

        if ($totals->vatAmount->isPositive()) {
            $voucherLines[] = [
                'account_id' => Account::where('code', 'ASA23')->firstOrFail()->id,
                'debit' => $totals->vatAmount->toString(),
                'credit' => '0',
            ];
        }

        $voucherLines[] = ['account_id' => $supplier->account_id, 'debit' => '0', 'credit' => $totals->total->toString()];

        // The supplier leg above already carries Round Off inside `total`;
        // INI31 takes the other side (+ debits it, - credits it).
        if ($roundOffLine = RoundOffPosting::line($totals->roundOff, creditWhenPositive: false)) {
            $voucherLines[] = $roundOffLine;
        }

        $tdsAccountId = null;

        if ($totals->tdsAmount->isPositive()) {
            $tdsAccountId = static::resolveTdsAccountId($data);

            if ($tdsAccountId === null) {
                throw new InvalidArgumentException(
                    'A TDS account is required when TDS is withheld, and this chart of accounts has no '
                    .'"TDS Payable" (LIA21) account to fall back on.'
                );
            }

            $voucherLines[] = ['account_id' => $tdsAccountId, 'debit' => '0', 'credit' => $totals->tdsAmount->toString()];
            $voucherLines[] = ['account_id' => $supplier->account_id, 'debit' => $totals->tdsAmount->toString(), 'credit' => '0'];
        }

        [$cashAmount, $bankAmount] = static::settlementSplit($data, $totals->settlementDue);
        $voucherLines = [...$voucherLines, ...static::settlementVoucherLines($data, $supplier, $cashAmount, $bankAmount)];

        $voucher = JournalVoucher::post(
            [
                // An edit reposts in its own PurchaseAmendment series: a
                // Purchase voucher would claim the next PU- number, which no
                // bill would ever carry (the edited bill keeps its own), and
                // leave a hole in that series (C7).
                'voucher_type' => $existing !== null ? VoucherType::PurchaseAmendment->value : VoucherType::Purchase->value,
                'date' => $data['date'],
                'narration' => $existing !== null
                    ? mb_substr("Edited purchase {$existing->purchase_number}: ".($data['narration'] ?? "Purchase from {$supplier->name}"), 0, 255)
                    : ($data['narration'] ?? "Purchase from {$supplier->name}"),
                'fiscal_year_id' => $targetFiscalYear->id,
                'reason' => $reason,
                'branch_id' => $placement->branchId,
                'project_id' => $data['project_id'] ?? null,
                // An edit may keep the project the bill was already posted
                // to even if it has since been completed or put on hold.
                'allow_inactive_project' => $existing !== null && JournalVoucher::isSameProject($data['project_id'] ?? null, $existing->project_id),
            ],
            $voucherLines,
            $actor,
            logCorrection: false,
            // Every line carries the same compact narration (item 10),
            // so the supplier's ledger reads "PU-42 - Cash Settlement".
            // An edited bill keeps its own number on every line, so the
            // supplier's ledger still reads the number printed on the bill.
            lineNarration: fn (JournalVoucher $voucher): string => SettlementNarration::line(
                $existing?->purchase_number ?? $voucher->printedNumber((string) $company->purchase_prefix),
                $data['payment_mode'],
            ),
        );

        $attributes = [
            'supplier_id' => $supplier->id,
            'store_id' => $storeId,
            'branch_id' => $placement->branchId,
            'project_id' => $data['project_id'] ?? null,
            'journal_voucher_id' => $voucher->id,
            'fiscal_year_id' => $targetFiscalYear->id,
            'bill_number' => $billNumber,
            'bill_number_key' => $billNumber,
            'pan_number' => $data['pan_number'] ?? null,
            'chalani_number' => $data['chalani_number'] ?? null,
            'date' => $data['date'],
            'payment_mode' => $data['payment_mode'],
            'bank_account_id' => $data['bank_account_id'] ?? null,
            'discount' => Money::of($data['discount'] ?? '0'),
            'discount_type' => $data['discount_type'] ?? 'flat',
            'taxable_amount' => $totals->taxableAmount,
            'nontaxable_amount' => $totals->nontaxableAmount,
            'vat_rate' => $totals->vatRate,
            'force_non_taxable' => $forceNonTaxable,
            'vat_amount' => $totals->vatAmount,
            'total' => $totals->total,
            'round_off' => $totals->roundOff,
            'cash_amount' => $cashAmount,
            'bank_amount' => $bankAmount,
            // The account TDS actually landed on, not the one that was
            // asked for: a bill withheld into the seeded default must say
            // so, or the ledger and the bill disagree about where the
            // money went.
            'tds_account_id' => $tdsAccountId,
            'tds_rate' => $data['tds_rate'] ?? null,
            'tds_amount' => $totals->tdsAmount,
            'narration' => $data['narration'] ?? null,
        ];

        if ($existing === null) {
            $purchase = static::create([
                ...$attributes,
                // Stored once, in the format bills have always printed
                // in, so a later prefix change never renumbers a printed
                // bill (flags G-18). An edit never touches it.
                'purchase_number' => $voucher->printedNumber((string) $company->purchase_prefix),
                'status' => 'posted',
                'created_by' => $actor->id,
            ]);
        } else {
            $purchase = $existing;
            $purchase->update([
                ...$attributes,
                'edited_at' => now(),
                'edited_by' => $actor->id,
                'edit_count' => (int) $purchase->edit_count + 1,
            ]);
        }

        foreach ($totals->lines as $index => $line) {
            $item = $context[$index]['item'];

            $bonusQuantity = $context[$index]['bonus_quantity'];

            $purchaseLine = $purchase->lines()->create([
                'item_id' => $item->id,
                'item_unit_id' => $context[$index]['item_unit_id'],
                'account_id' => $accountIds[$index],
                'quantity' => $line->quantity,
                'bonus_quantity' => $bonusQuantity,
                'unit_conversion_factor' => $line->conversionFactor,
                'rate' => $line->rate,
                'discount' => $line->discountValue,
                'discount_type' => $line->discountType,
                'vatable' => $line->vatable,
                'note' => $context[$index]['note'],
                'line_total' => $line->lineTotal,
                'net_value' => $netValues[$index],
                'vat_amount' => $vatShares[$index],
                'tds_amount' => $tdsShares[$index],
                'round_off' => $roundOffShares[$index],
            ]);

            if ($item->is_stockable) {
                // Stock records the FULL physical quantity received
                // (paid + bonus) in base units; the movement's value
                // stays the paid-only net value, so
                // Item::recordStockMovement()'s automatic value/quantity
                // division prices every base unit - paid or bonus -
                // identically and correctly lower (item 3).
                $stockBaseQuantity = $line->quantity->plus($bonusQuantity)->multipliedBy($line->conversionFactor);

                if ($item->isPerpetual()) {
                    // cost_value is exactly the net value just debited to
                    // the class account above, so the item's subledger
                    // and the GL move by the same figure (invariant P1).
                    $item->recordStockMovement(
                        StockMovementType::Purchase,
                        $stockBaseQuantity,
                        $data['date'],
                        $storeId,
                        $purchaseLine,
                        null,
                        $netValues[$index],
                        costValue: $netValues[$index],
                    );
                } else {
                    $item->recordStockMovement(
                        StockMovementType::Purchase,
                        $stockBaseQuantity,
                        $data['date'],
                        $storeId,
                        $purchaseLine,
                        null,
                        $netValues[$index],
                    );
                }
            }
        }

        return $purchase;
    }

    /**
     * Cancels this purchase by posting a Reversal voucher that mirrors the
     * original (voucher rows are immutable everywhere in this app), flags the
     * stock this bill brought in as cancelled, and records who cancelled it,
     * when and why.
     *
     * Refused while any live return or payment allocation still points at the
     * bill, and refused when the stock it brought in has already been sold on:
     * cancelling then would drive the store negative and corrupt every
     * valuation after it. `allow_negative_stock` tenants opt out of that last
     * check for trading items, the same setting the rest of the app honours;
     * raw material and finished goods are always checked (M08b).
     */
    public function cancel(User $actor, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required to cancel a purchase.');
        }

        DB::transaction(function () use ($actor, $reason) {
            /** @var self $purchase */
            $purchase = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if ($purchase->status === 'cancelled') {
                throw new InvalidArgumentException('This purchase has already been cancelled.');
            }

            $lineIds = $purchase->lines()->orderBy('id')->pluck('id');

            // Blockers are read outside the branch access scope (plan 12,
            // section 5.7): a restricted canceller must not be able to miss a
            // live return or a payment filed in a branch they cannot see, and
            // cancel a bill that is still returned against or paid.
            if (BranchContext::unrestricted(fn () => PurchaseReturnLine::whereIn('purchase_line_id', $lineIds)
                ->whereHas('purchaseReturn', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists())) {
                throw new InvalidArgumentException('Cannot cancel a purchase that has partial returns against it.');
            }

            if (BranchContext::unrestricted(fn () => $purchase->paymentAllocations()
                ->whereHas('payment', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists())) {
                throw new InvalidArgumentException('Cannot cancel a purchase that has a payment made against it.');
            }

            $movements = static::liveStockMovements($lineIds);

            static::assertStockRemovable($movements);

            // The reversal stays in the purchase's branch: reverse() keeps the
            // original's origin branch and every line's branch, and still
            // checks that the actor may post there.
            $reversal = JournalVoucher::reverse(
                BranchContext::unrestricted(fn () => $purchase->journalVoucher()->firstOrFail()),
                $actor,
                "Cancellation of purchase #{$purchase->id}: {$reason}",
            );

            ItemStockMovement::whereIn('id', $movements->pluck('id'))->update(['cancelled' => true]);

            $purchase->update([
                'status' => 'cancelled',
                'bill_number_key' => null,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'reversal_journal_voucher_id' => $reversal->id,
            ]);

            $this->setRawAttributes($purchase->getAttributes(), true);
        });
    }

    /**
     * Locks the bill's stockable items, ascending id, after the supplier and
     * before the fiscal year (the posting lock order, Item::lockForStockOut()).
     *
     * Taken whether or not the tenant allows negative stock: the lock is about
     * ordering, not the stock check. Left to the line and stock-movement
     * inserts (InnoDB's foreign-key check takes a shared lock on each items
     * row) or to ItemPurchasePriceUpdater on a Yes, these rows would be taken
     * in line order while this bill holds the fiscal year, against a sale,
     * return or stock adjustment that holds them in id order (flags PUR-21).
     * Non-stockable items are left to be taken after the fiscal year: no
     * posting locks them before it.
     *
     * @param  array<int, array{item_id: int|string}>  $lines
     */
    private static function lockStockItems(array $lines): void
    {
        Item::lockForStockOut(Item::query()
            ->whereIn('id', array_column($lines, 'item_id'))
            ->where('is_stockable', true)
            ->pluck('id')
            ->all());
    }

    /**
     * The not-yet-cancelled stock movements the given purchase lines brought
     * in - what cancel() and amend() take back out.
     *
     * @param  Collection<int, int>  $lineIds
     * @return Collection<int, ItemStockMovement>
     */
    private static function liveStockMovements(Collection $lineIds): Collection
    {
        return ItemStockMovement::query()
            ->where('reference_type', (new PurchaseLine)->getMorphClass())
            ->whereIn('reference_id', $lineIds)
            ->where('cancelled', false)
            ->get();
    }

    /**
     * Refuses to take stock back out of a store it is no longer in.
     *
     * The item rows are locked first (ascending id, the app-wide order that
     * keeps two concurrent stock-out postings from deadlocking), so the stock
     * read below cannot change underneath this transaction.
     *
     * Raw material and finished goods are checked even when the tenant
     * allows negative stock (M08b): the stock must still be there on every
     * day from the purchase date on, or the moving average breaks. Only
     * those items are locked then, so a trading-only bill cancels exactly as
     * before.
     *
     * An edit (`$action = 'edit'`) runs the very same check on the old
     * lines' movements, because it takes all of that stock out before
     * bringing the edited quantities in: an edit is never allowed where a
     * cancellation would be refused.
     *
     * @param  Collection<int, ItemStockMovement>  $movements
     * @param  'cancel'|'edit'  $action
     */
    private static function assertStockRemovable(Collection $movements, string $action = 'cancel'): void
    {
        if ($movements->isEmpty()) {
            return;
        }

        $allowNegative = CompanySetting::current()->allow_negative_stock;
        $itemIds = $movements->pluck('item_id')->unique()->sort()->values()->all();

        if ($allowNegative) {
            $itemIds = PerpetualStockGuard::perpetualItemIds($itemIds);

            if ($itemIds === []) {
                return;
            }
        }

        $items = Item::lockForStockOut($itemIds)->keyBy('id');

        PerpetualStockGuard::assertCanRemove($movements, $items, "Cannot {$action} this purchase");

        if ($allowNegative) {
            return;
        }

        foreach ($movements->groupBy(['item_id', 'store_id']) as $itemId => $byStore) {
            /** @var Collection<int, Collection<int, ItemStockMovement>> $byStore */
            foreach ($byStore as $storeId => $group) {
                $removing = Quantity::sum($group->map(
                    fn (ItemStockMovement $movement): Quantity => Quantity::of($movement->quantity)
                ));
                $item = $items[$itemId];
                $available = $item->currentStock((int) $storeId);

                if ($available->isLessThan($removing)) {
                    $doing = $action === 'edit' ? 'editing' : 'cancelling';

                    throw new InvalidArgumentException(
                        "Cannot {$action} this purchase: only {$available->formatQuantity()} of {$item->name} "
                        ."remain in stock, but {$doing} would remove {$removing->formatQuantity()}."
                    );
                }
            }
        }
    }

    /**
     * At most one LIVE purchase may carry a given (supplier, fiscal year, bill number).
     * Checked here, inside the transaction and behind the supplier row lock, so
     * the user gets this sentence rather than a unique-constraint stack trace;
     * the index on purchases.bill_number_key is the backstop.
     *
     * The rule is company-wide, like that index, so the lookup runs outside
     * the branch access scope: a restricted clerk re-entering a bill already
     * filed in another branch gets this sentence, not a constraint error.
     *
     * $exceptId is the bill being edited, which may of course keep its own
     * number.
     */
    private static function assertBillNumberUnused(Supplier $supplier, ?string $billNumber, int $fiscalYearId, ?int $exceptId = null): void
    {
        if ($billNumber === null) {
            return;
        }

        $existing = BranchContext::unrestricted(fn () => static::where('supplier_id', $supplier->id)
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('bill_number_key', $billNumber)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->value('id'));

        if ($existing !== null) {
            throw new InvalidArgumentException(
                "Bill number {$billNumber} has already been entered for {$supplier->name} (purchase #{$existing}). "
                .'Cancel that purchase first if this one replaces it.'
            );
        }
    }

    /**
     * TDS (item 1): a rate takes precedence over a typed amount, computed
     * exactly as `(taxable + nontaxable) x rate` in one HalfUp rounding
     * (Money::percent), never as a float multiplication.
     *
     * The cap at the base is NOT applied by silently clamping here: a rate
     * is validated at 0 to 100 on the way in, so the product can never
     * exceed the base, and a rate that somehow does (a direct model call
     * from an import or a console script) is handed to DocumentCalculator
     * as-is so it throws `tds_exceeds_base` instead of quietly withholding
     * a different amount than the one asked for (CONTRACTS C3 step 8).
     *
     * Falls back to a directly-typed tds_amount when no rate is given, which
     * keeps every existing caller working unchanged.
     *
     * @param  array<string, mixed>  $data
     */
    private static function resolveTdsAmount(array $data, Money $base): Money
    {
        $rate = $data['tds_rate'] ?? null;

        if ($rate !== null && $rate !== '') {
            // A percentage is a plain 2-decimal string (CONTRACTS C1), so the
            // rate is normalised through the strict parser first: that is what
            // turns a JSON float like 1.5 into "1.50" without (string) ever
            // touching it, and what refuses "1.555" instead of rounding it.
            return $base->percent(Money::of($rate)->toString());
        }

        return Money::of($data['tds_amount'] ?? '0');
    }

    /**
     * Where TDS is withheld to when the form did not pick an account: the
     * seeded "TDS Payable" liability (LIA21). A tenant whose chart predates
     * that account, or who removed it, still gets the explicit error rather
     * than a silently misfiled credit.
     *
     * @param  array<string, mixed>  $data
     */
    private static function resolveTdsAccountId(array $data): ?int
    {
        if (! empty($data['tds_account_id'])) {
            return (int) $data['tds_account_id'];
        }

        $defaultId = Account::where('code', 'LIA21')->value('id');

        return $defaultId === null ? null : (int) $defaultId;
    }

    private static function normalisedBillNumber(mixed $billNumber): ?string
    {
        $billNumber = trim((string) ($billNumber ?? ''));

        return $billNumber === '' ? null : $billNumber;
    }

    /**
     * Each line's value after its own discount AND its share of the header
     * discount, excluding VAT - the figure CONTRACTS C10 wants on the stock
     * movement and CONTRACTS C6 cuts return shares from.
     *
     * The calculator has already split the header discount between the vatable
     * and exempt groups exactly; this splits each group's share over the lines
     * in it, again largest-remainder, so the line values always add back up to
     * the taxable and non-taxable amounts to the paisa.
     *
     * @return list<Money>
     */
    private static function lineNetValues(DocumentTotals $totals): array
    {
        $indexes = array_keys($totals->lines);

        $vatableWeights = array_map(
            static fn (int $index): Money => $totals->lines[$index]->vatable ? $totals->lines[$index]->lineTotal : Money::zero(),
            $indexes
        );
        $nonVatableWeights = array_map(
            static fn (int $index): Money => $totals->lines[$index]->vatable ? Money::zero() : $totals->lines[$index]->lineTotal,
            $indexes
        );

        $vatableShares = static::sharesOf($totals->headerDiscountVatable, $vatableWeights);
        $nonVatableShares = static::sharesOf($totals->headerDiscountNonVatable, $nonVatableWeights);

        return array_map(
            static fn (int $index): Money => $totals->lines[$index]->lineTotal
                ->minus($vatableShares[$index])
                ->minus($nonVatableShares[$index]),
            $indexes
        );
    }

    /**
     * Splits a document-level amount over the given weights with no paisa lost.
     * Nothing to split, or nothing to split it over, gives all zeroes rather
     * than an exception - a bill with no VAT or no TDS is perfectly normal.
     *
     * @param  list<Money>  $weights
     * @return list<Money>
     */
    private static function sharesOf(Money $amount, array $weights): array
    {
        if ($amount->isZero() || ! Money::sum($weights)->isPositive()) {
            return array_map(static fn (): Money => Money::zero(), $weights);
        }

        return $amount->allocate($weights);
    }

    /**
     * One debit per destination account, each the exact sum of its lines' net
     * values. Because those net values already carry the header discount, the
     * discount reaches the ledger split across the very accounts it discounted,
     * with no separate "discount received" account and no leftover paisa.
     *
     * @param  list<int>  $accountIds
     * @param  list<Money>  $netValues
     * @return list<array{account_id: int, debit: string, credit: string}>
     */
    private static function expenseVoucherLines(array $accountIds, array $netValues): array
    {
        /** @var array<int, Money> $totals */
        $totals = [];

        foreach ($accountIds as $index => $accountId) {
            $totals[$accountId] = ($totals[$accountId] ?? Money::zero())->plus($netValues[$index]);
        }

        $voucherLines = [];

        foreach ($totals as $accountId => $amount) {
            if ($amount->isZero()) {
                continue;
            }

            $voucherLines[] = ['account_id' => $accountId, 'debit' => $amount->toString(), 'credit' => '0'];
        }

        return $voucherLines;
    }

    /**
     * How much of the amount due was settled in cash and how much through the
     * bank. Both columns are always written, whatever the payment mode, so
     * outstandingAmount() never has to guess.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Money, 1: Money}
     */
    private static function settlementSplit(array $data, Money $settlementDue): array
    {
        return match ($data['payment_mode']) {
            'cash' => [$settlementDue, Money::zero()],
            'bank' => [Money::zero(), $settlementDue],
            'partial' => static::partialSplit($data, $settlementDue),
            'credit' => [Money::zero(), Money::zero()],
            default => throw new InvalidArgumentException("Unknown payment mode: {$data['payment_mode']}"),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Money, 1: Money}
     */
    private static function partialSplit(array $data, Money $settlementDue): array
    {
        $cash = Money::of($data['cash_amount'] ?? '0');
        $bank = Money::of($data['bank_amount'] ?? '0');

        DocumentCalculator::assertExactSplit($settlementDue, $cash, $bank);

        return [$cash, $bank];
    }

    /**
     * The money-out side of the voucher: what left the till or the bank, and
     * the matching debit that reduces what the supplier is owed.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{account_id: int, debit: string, credit: string}>
     */
    private static function settlementVoucherLines(array $data, Supplier $supplier, Money $cash, Money $bank): array
    {
        if ($bank->isPositive() && empty($data['bank_account_id'])) {
            throw new InvalidArgumentException('A bank account is required when part of the bill is paid from a bank.');
        }

        $lines = [];

        if ($cash->isPositive()) {
            $lines[] = [
                'account_id' => Account::where('code', 'AS1')->firstOrFail()->id,
                'debit' => '0',
                'credit' => $cash->toString(),
            ];
        }

        if ($bank->isPositive()) {
            $lines[] = ['account_id' => $data['bank_account_id'], 'debit' => '0', 'credit' => $bank->toString()];
        }

        if ($lines === []) {
            return [];
        }

        $lines[] = ['account_id' => $supplier->account_id, 'debit' => $cash->plus($bank)->toString(), 'credit' => '0'];

        return $lines;
    }

    /**
     * Net cost per BASE unit: what one piece really cost after every discount
     * and before VAT. Buying 2 Box of 12 for Rs 1,200 costs Rs 50 a piece, not
     * Rs 1,200 - the audit found the entered-unit gross rate being stored
     * against the base quantity, which values stock 24x too high (P0-17).
     *
     * A single HalfUp division to 4 decimals, never a divide-then-round.
     */
    private static function unitCostRate(Money $value, Quantity $baseQuantity): ?Quantity
    {
        if ($baseQuantity->isZero()) {
            return null;
        }

        return Quantity::of(
            $value->toBigDecimal()->dividedBy($baseQuantity->toBigDecimal(), 4, RoundingMode::HalfUp)
        );
    }

    /**
     * Resolves a line's optional item_unit_id against the item's already-
     * loaded `units` relation. Mirrors Sale::resolveItemUnit() exactly - see
     * that method's docblock for the full rationale, including why a null/
     * missing item_unit_id is a guaranteed behavior-preserving no-op.
     *
     * The factor comes back as a decimal string, never a float: it is about to
     * multiply a quantity, and a float would reintroduce exactly the drift the
     * money foundation exists to remove.
     *
     * @return array{0: int|null, 1: string}
     */
    private static function resolveItemUnit(Item $item, mixed $itemUnitId): array
    {
        if ($itemUnitId === null || $itemUnitId === '') {
            return [null, '1'];
        }

        $itemUnit = $item->units->firstWhere('id', (int) $itemUnitId);

        if (! $itemUnit) {
            throw new InvalidArgumentException("Unit [{$itemUnitId}] does not belong to item [{$item->id}].");
        }

        return [$itemUnit->id, (string) $itemUnit->conversion_factor];
    }
}
