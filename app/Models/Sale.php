<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Enums\StockMovementType;
use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToBranch;
use App\Support\Billing\BillingException;
use App\Support\Billing\DocumentCalculator;
use App\Support\Billing\DocumentTotals;
use App\Support\Billing\LineTotals;
use App\Support\Billing\RoundOffPosting;
use App\Support\Branches\BranchContext;
use App\Support\Branches\DocumentBranch;
use App\Support\Inventory\PerpetualCosting;
use App\Support\Inventory\PerpetualStockGuard;
use App\Support\Manufacturing\ManufacturingAccounts;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\SettlementNarration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A sale posts only the money side to the ledger (customer/cash-bank,
 * sales revenue, VAT, optional TDS) via JournalVoucher::post() - it never
 * posts an inventory-asset/COGS line. Legacy day_khata runs periodic, not
 * perpetual, inventory accounting (confirmed via an explicit docblock in
 * the legacy StockAdjustmentController); stock quantity is tracked
 * separately through Item::recordStockMovement(), fully decoupled from
 * the ledger. See day-khata-multi-tenant mem.md for the full research
 * this was built from.
 *
 * The one exception is a perpetual item (MC1: Raw Material or Finished Good,
 * MC8). Its line also relieves inventory at cost inside the SAME voucher:
 * Dr Cost of Goods Sold (EXE10) / Cr the item's class account (AS12/AS14),
 * at exactly the `cost_value` written on that line's stock movement, so the
 * GL and the perpetual subledger can never disagree (P1) and cancel() undoes
 * both through the voucher reversal and the cancelled movement. Trading
 * items post no inventory line at all, exactly as before.
 *
 * Every rupee on this document is computed by App\Support\Billing\
 * DocumentCalculator (CONTRACTS C3) and held as App\Support\Money\Money.
 * There is no float arithmetic anywhere in this class: the 2026-09-11 audit
 * measured 0.39% of two-decimal products rounding the wrong way under PHP's
 * round() (P0-1), and the browser preview disagreeing with the stored bill
 * (P0-8). Both sides now run the same algorithm on exact decimals.
 */
#[Fillable([
    'customer_id', 'agent_id', 'commission_amount', 'store_id', 'journal_voucher_id', 'fiscal_year_id',
    'invoice_number', 'buyer_name', 'buyer_pan', 'buyer_address',
    'invoice_type', 'chalani_number', 'date', 'payment_mode',
    'bank_account_id', 'discount', 'discount_type', 'discount_amount', 'taxable_amount', 'nontaxable_amount',
    'vat_rate', 'vat_amount', 'total', 'round_off', 'cash_amount', 'bank_amount',
    'tds_account_id', 'tds_amount', 'narration', 'status', 'created_by',
    'cancelled_at', 'cancelled_by', 'cancel_reason', 'reversal_journal_voucher_id', 'branch_id',
    'project_id',
])]
class Sale extends Model
{
    use BelongsToBranch;

    /** An abbreviated tax invoice may not be issued above this value (IRD rule). */
    private const ABBREVIATED_INVOICE_CEILING = '10000.00';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
            'discount' => Decimal::class.':2',
            'discount_amount' => Decimal::class.':2',
            'taxable_amount' => Decimal::class.':2',
            'nontaxable_amount' => Decimal::class.':2',
            'vat_rate' => Decimal::class.':2',
            'vat_amount' => Decimal::class.':2',
            'total' => Decimal::class.':2',
            'round_off' => Decimal::class.':2',
            'cash_amount' => Decimal::class.':2',
            'bank_amount' => Decimal::class.':2',
            'tds_amount' => Decimal::class.':2',
            'commission_amount' => Decimal::class.':2',
            'branch_id' => 'integer',
            'project_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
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
     * The Reversal voucher posted when this sale was cancelled (C5), or null
     * while it is still live.
     *
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function reversalJournalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'reversal_journal_voucher_id');
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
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
     * The project (cost centre) every line of this sale's voucher is tagged with.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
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
     * @return HasMany<SaleLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class);
    }

    /**
     * @return HasMany<SalesReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    /**
     * @return HasMany<ReceiptAllocation, $this>
     */
    public function receiptAllocations(): HasMany
    {
        return $this->hasMany(ReceiptAllocation::class);
    }

    /**
     * What the customer still owes on this invoice, exactly (CONTRACTS C7/T04
     * item 4). The single source of truth for Receipt::post()'s
     * over-allocation guard, the aged-receivables report and the debtors list,
     * so those can never drift apart.
     *
     *   total
     *   - tds_amount                (withheld by the buyer, never collectable)
     *   - settled_at_posting        (settlement_due for cash/bank/partial, 0 for credit)
     *   - net credit of posted returns
     *   + refunds already paid out on those returns
     *   - allocations of non-cancelled receipts
     *
     * Two rules the audit forced:
     *
     * - TDS is subtracted (P1 "Ledger and balances"): a credit invoice with
     *   TDS could never be settled before, because the buyer only ever pays
     *   `total - tds`, leaving the invoice permanently short.
     * - Only `status = 'posted'` returns count (P0-13). A pending request has
     *   no money effect at all and a rejected one never had any; counting them
     *   permanently understated what the customer owed.
     *
     * A return's own credit to the customer is `return.total` less the TDS
     * that return actually reversed, read from `sales_returns.tds_amount`.
     * That column stores what the credit-note voucher posted (the sum of the
     * per-line C6 shares), so the customer balance and the ledger can never
     * disagree. Re-deriving the share here as `tds x returned / total` looked
     * equivalent but drifts by a paisa once a note has several lines and a
     * header discount, because the per-line shares round independently.
     */
    public function outstandingAmount(): Money
    {
        $total = Money::of($this->total);
        $tds = Money::of($this->tds_amount);
        $settlementDue = $total->minus($tds);

        $settledAtPosting = $this->payment_mode === 'credit' ? Money::zero() : $settlementDue;

        $returnedNet = Money::zero();
        $refunded = Money::zero();

        // Returns and receipt allocations are read outside the branch access
        // scope (plan 12, section 5.7, BR07): a receipt taken in another
        // branch still settles this invoice, so what is due on it must not
        // depend on who is looking.
        $postedReturns = BranchContext::unrestricted(fn () => $this->returns()
            ->where('status', 'posted')
            ->orderBy('id')
            ->get(['id', 'total', 'tds_amount', 'refund_journal_voucher_id']));

        foreach ($postedReturns as $return) {
            $credit = Money::of($return->total)->minus(Money::of($return->tds_amount));

            $returnedNet = $returnedNet->plus($credit);

            if ($return->refund_journal_voucher_id !== null) {
                $refunded = $refunded->plus($credit);
            }
        }

        $allocated = Money::sum(
            BranchContext::unrestricted(fn () => $this->receiptAllocations()
                ->whereHas('receipt', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->pluck('amount'))
                ->map(fn ($amount) => Money::of($amount))
        );

        return $settlementDue
            ->minus($settledAtPosting)
            ->minus($returnedNet)
            ->plus($refunded)
            ->minus($allocated);
    }

    /**
     * outstandingAmount() for many invoices in two queries in total, not two
     * per invoice (the party-wise report would otherwise ask every credit
     * invoice separately). The same rule as outstandingAmount(), term by
     * term: what is due after TDS, less what was settled at posting, less
     * the net credit of posted returns, plus the refunds already paid out on
     * them, less allocations of non-cancelled receipts. Returns and
     * allocations are read outside the branch access scope, for the same
     * reason as there.
     *
     * Pass a few hundred invoices at a time (chunk(500)) to stay inside the
     * database's bound-parameter limit.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, static>  $sales  needs id, total, tds_amount, payment_mode
     * @return array<int, Money>
     */
    public static function outstandingAmounts(\Illuminate\Database\Eloquent\Collection $sales): array
    {
        $ids = $sales->modelKeys();

        if ($ids === []) {
            return [];
        }

        $returns = BranchContext::unrestricted(fn () => SalesReturn::query()
            ->whereIn('sale_id', $ids)
            ->where('status', 'posted')
            ->get(['id', 'sale_id', 'total', 'tds_amount', 'refund_journal_voucher_id']))
            ->groupBy('sale_id');

        $allocations = BranchContext::unrestricted(fn () => ReceiptAllocation::query()
            ->whereIn('sale_id', $ids)
            ->whereHas('receipt', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->get(['sale_id', 'amount']))
            ->groupBy('sale_id');

        $outstanding = [];

        foreach ($sales as $sale) {
            $settlementDue = Money::of($sale->total)->minus(Money::of($sale->tds_amount));
            $settledAtPosting = $sale->payment_mode === 'credit' ? Money::zero() : $settlementDue;

            $returnedNet = Money::zero();
            $refunded = Money::zero();

            foreach ($returns->get($sale->id, []) as $return) {
                $credit = Money::of($return->total)->minus(Money::of($return->tds_amount));

                $returnedNet = $returnedNet->plus($credit);

                if ($return->refund_journal_voucher_id !== null) {
                    $refunded = $refunded->plus($credit);
                }
            }

            $allocated = Money::sum(
                collect($allocations->get($sale->id, []))->map(fn ($allocation) => Money::of($allocation->amount))
            );

            $outstanding[$sale->id] = $settlementDue
                ->minus($settledAtPosting)
                ->minus($returnedNet)
                ->plus($refunded)
                ->minus($allocated);
        }

        return $outstanding;
    }

    /**
     * The rupee amount the header discount removed from this bill.
     *
     * Stored at posting since this rewrite (see the 2026_09_12_040000
     * migration): `discount` alone is ambiguous (a raw percentage when
     * `discount_type` is 'percentage') and the old algebraic reconstruction
     * from `taxable_amount` cannot be exact once the discount is split
     * proportionally between the taxable and exempt subtotals (C3 step 4).
     */
    public function discountAmount(): Money
    {
        return Money::of($this->discount_amount);
    }

    /**
     * Computes the sale's totals, posts one balanced JournalVoucher for
     * the money side, creates the Sale + SaleLine rows, and records a
     * stock movement per stockable line.
     *
     * The VAT rate is never taken from the request: it is always the tenant's
     * `CompanySetting::default_vat_rate` (audit P1 - the rate used to be
     * whatever the browser sent). A PAN invoice forces the rate to 0 and every
     * line non-taxable through the calculator's `force_non_taxable`, which is
     * what closes P0-10: PAN bills used to charge a hidden 13% that the PDF
     * then hid from the customer while it still posted to LIA20.
     *
     * @param  array{customer_id: int, chalani_number?: string|null, date: string, payment_mode: string, bank_account_id?: int|null, discount?: string|float, discount_type?: string, cash_amount?: string|float|null, bank_amount?: string|float|null, tds_account_id?: int|null, tds_amount?: string|float, round_off?: string|float|null, agent_id?: int|null, commission_amount?: string|float, narration?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, expected_total?: string|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, discount?: string|float, discount_type?: string}>  $lines
     */
    public static function post(array $data, array $lines, User $actor): self
    {
        return DB::transaction(function () use ($data, $lines, $actor) {
            $settings = CompanySetting::current();
            $customer = Customer::findOrFail($data['customer_id']);
            $invoiceType = static::resolveInvoiceType($customer, $data['invoice_type'] ?? null, $settings);
            // Branch and store together (plan 12, I5/I6): the requested
            // branch, else the store's, else the actor's posting branch; the
            // store defaults inside that branch. The voucher below and the
            // row are filed under this same branch.
            $placement = DocumentBranch::forStoreDocument($actor, $data['branch_id'] ?? null, $data['store_id'] ?? null, $settings);
            $storeId = $placement->requireStoreId();

            $items = Item::with('units')->whereIn('id', collect($lines)->pluck('item_id'))->get()->keyBy('id');

            [$calculatorLines, $preparedLines] = static::prepareLines($lines, $items);

            $totals = DocumentCalculator::calculate($calculatorLines, [
                'vat_rate' => $settings->default_vat_rate,
                'discount' => $data['discount'] ?? '0',
                'discount_type' => $data['discount_type'] ?? 'flat',
                'tds_amount' => $data['tds_amount'] ?? '0',
                'round_off' => $settings->effectiveRoundOff($data['round_off'] ?? null),
                'force_non_taxable' => $invoiceType === 'pan',
                'expected_total' => $data['expected_total'] ?? null,
            ]);

            static::assertAbbreviatedCeiling($invoiceType, $totals->total);

            $commissionAmount = static::validatedCommission($data, $totals->total);
            $agentId = $data['agent_id'] ?? null;
            $agent = $agentId ? Agent::findOrFail($agentId) : null;

            $saleDate = CarbonImmutable::parse($data['date'])->toDateString();

            static::assertStockAvailable($preparedLines, $totals, $storeId, $settings, $saleDate);

            // Costed only now, after assertStockAvailable() has locked the
            // items (MC3: issueCost() is called under the item lock) and
            // before the voucher takes the fiscal year, so the COGS lines
            // below and the movements persistLines() writes carry the very
            // same figures.
            $perpetualCosts = static::perpetualCostByLine($preparedLines, $totals, $saleDate);

            $tdsAccountId = $data['tds_account_id'] ?? null;

            if ($totals->tdsAmount->isPositive() && ! $tdsAccountId) {
                throw new InvalidArgumentException('A TDS account is required when a TDS amount is set.');
            }

            [$paymentMode, $cashAmount, $bankAmount, $bankAccountId] = static::resolvePayment($data, $totals->settlementDue);

            $projectId = isset($data['project_id']) && $data['project_id'] !== '' ? (int) $data['project_id'] : null;

            $voucher = JournalVoucher::post(
                [
                    'voucher_type' => static::voucherTypeFor($invoiceType)->value,
                    'date' => $data['date'],
                    'narration' => $data['narration'] ?? "Sale to {$customer->name}",
                    'branch_id' => $placement->branchId,
                    'project_id' => $projectId,
                ],
                static::voucherLines($customer, $totals, $preparedLines, $paymentMode, $cashAmount, $bankAmount, $bankAccountId, $tdsAccountId, $agent, $commissionAmount, $perpetualCosts),
                $actor,
                // Every line of this voucher carries the same compact
                // narration (audit section 3 "Sales", "ledger narrations"), so
                // the customer's ledger reads "S-42 - Cash Settlement"
                // instead of a bare "Sale total"/"Settlement". The invoice
                // number comes from this voucher's own number (C7), so it is
                // resolved inside post() once that number exists.
                lineNarration: fn (JournalVoucher $voucher): string => SettlementNarration::line(static::invoiceNumberFor($invoiceType, $voucher, $settings), $paymentMode),
            );

            $sale = static::create([
                'customer_id' => $customer->id,
                'agent_id' => $agentId,
                'commission_amount' => $commissionAmount,
                'store_id' => $storeId,
                'branch_id' => $placement->branchId,
                'project_id' => $projectId,
                'journal_voucher_id' => $voucher->id,
                'fiscal_year_id' => $voucher->fiscal_year_id,
                'invoice_number' => static::invoiceNumberFor($invoiceType, $voucher, $settings),
                'buyer_name' => $customer->name,
                'buyer_pan' => $customer->tpin,
                'buyer_address' => $customer->address,
                'invoice_type' => $invoiceType,
                'chalani_number' => $data['chalani_number'] ?? null,
                'date' => $data['date'],
                'payment_mode' => $paymentMode,
                'bank_account_id' => $bankAccountId,
                'discount' => static::storedHeaderDiscount($data, $totals),
                'discount_type' => $data['discount_type'] ?? 'flat',
                'discount_amount' => $totals->headerDiscount,
                'taxable_amount' => $totals->taxableAmount,
                'nontaxable_amount' => $totals->nontaxableAmount,
                'vat_rate' => $totals->vatRate,
                'vat_amount' => $totals->vatAmount,
                'total' => $totals->total,
                'round_off' => $totals->roundOff,
                'cash_amount' => $paymentMode === 'partial' ? $cashAmount : null,
                'bank_amount' => $paymentMode === 'partial' ? $bankAmount : null,
                'tds_account_id' => $tdsAccountId,
                'tds_amount' => $totals->tdsAmount,
                'narration' => $data['narration'] ?? null,
                'status' => 'posted',
                'created_by' => $actor->id,
            ]);

            static::persistLines($sale, $preparedLines, $totals, $storeId, $data['date'], $perpetualCosts);

            return $sale;
        });
    }

    /**
     * The bill post() would issue for this cart, computed and never saved.
     *
     * Runs the same line preparation and the same DocumentCalculator call as
     * post(), then fills an unsaved Sale (with its lines, items and customer
     * set as relations) so the invoice views can render it exactly as they
     * render a stored one. Nothing is written: no voucher, no invoice number,
     * no stock movement. Stock and settlement rules are deliberately not
     * checked - an estimate is a price, not a posting - so the payment fields
     * are taken as the cashier has them right now.
     *
     * @param  array{customer_id: int, chalani_number?: string|null, date: string, payment_mode?: string|null, discount?: string|float, discount_type?: string, cash_amount?: string|float|null, bank_amount?: string|float|null, tds_amount?: string|float, narration?: string|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, discount?: string|float, discount_type?: string, bonus_quantity?: string|float|null}>  $lines
     */
    public static function estimate(array $data, array $lines): self
    {
        $settings = CompanySetting::current();
        $customer = Customer::findOrFail($data['customer_id']);
        $invoiceType = static::resolveInvoiceType($customer, $data['invoice_type'] ?? null, $settings);

        $items = Item::with('units')->whereIn('id', collect($lines)->pluck('item_id'))->get()->keyBy('id');

        [$calculatorLines, $preparedLines] = static::prepareLines($lines, $items);

        $totals = DocumentCalculator::calculate($calculatorLines, [
            'vat_rate' => $settings->default_vat_rate,
            'discount' => $data['discount'] ?? '0',
            'discount_type' => $data['discount_type'] ?? 'flat',
            'tds_amount' => $data['tds_amount'] ?? '0',
            'round_off' => $settings->effectiveRoundOff($data['round_off'] ?? null),
            'force_non_taxable' => $invoiceType === 'pan',
            'expected_total' => null,
        ]);

        static::assertAbbreviatedCeiling($invoiceType, $totals->total);

        $paymentMode = $data['payment_mode'] ?? 'credit';

        $sale = new static([
            'customer_id' => $customer->id,
            'buyer_name' => $customer->name,
            'buyer_pan' => $customer->tpin,
            'buyer_address' => $customer->address,
            'invoice_type' => $invoiceType,
            'chalani_number' => $data['chalani_number'] ?? null,
            'date' => $data['date'],
            'payment_mode' => $paymentMode,
            'discount' => static::storedHeaderDiscount($data, $totals),
            'discount_type' => $data['discount_type'] ?? 'flat',
            'discount_amount' => $totals->headerDiscount,
            'taxable_amount' => $totals->taxableAmount,
            'nontaxable_amount' => $totals->nontaxableAmount,
            'vat_rate' => $totals->vatRate,
            'vat_amount' => $totals->vatAmount,
            'total' => $totals->total,
            'round_off' => $totals->roundOff,
            'cash_amount' => $paymentMode === 'partial' ? Money::ofNullable($data['cash_amount'] ?? null) : null,
            'bank_amount' => $paymentMode === 'partial' ? Money::ofNullable($data['bank_amount'] ?? null) : null,
            'tds_amount' => $totals->tdsAmount,
            'narration' => $data['narration'] ?? null,
        ]);

        $saleLines = [];

        foreach ($preparedLines as $index => $prepared) {
            /** @var LineTotals $line */
            $line = $totals->lines[$index];
            $item = $prepared['item'];

            $saleLine = new SaleLine([
                'item_id' => $item->id,
                'item_unit_id' => $prepared['item_unit_id'],
                'quantity' => $line->quantity,
                'bonus_quantity' => $prepared['bonus_quantity'],
                'unit_conversion_factor' => $line->conversionFactor,
                'rate' => $line->rate,
                'discount' => $line->discountValue,
                'discount_type' => $line->discountType,
                'discount_amount' => $line->discountAmount,
                'vatable' => $line->vatable,
                'line_total' => $line->lineTotal,
            ]);
            $saleLine->setRelation('item', $item);
            $saleLine->setRelation('itemUnit', $prepared['item_unit_id'] ? $item->units->firstWhere('id', $prepared['item_unit_id']) : null);

            $saleLines[] = $saleLine;
        }

        $sale->setRelation('customer', $customer);
        $sale->setRelation('lines', (new SaleLine)->newCollection($saleLines));

        return $sale;
    }

    /**
     * Turns the request's lines into calculator input plus the item/unit
     * context the persistence step needs afterwards.
     *
     * `vatable` comes from the item, never from the request - the browser has
     * no say in whether a line carries VAT.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  Collection<int, Item>  $items
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private static function prepareLines(array $lines, $items): array
    {
        $calculatorLines = [];
        $preparedLines = [];

        foreach ($lines as $line) {
            if (! $items->has($line['item_id'])) {
                throw new InvalidArgumentException("Unknown item [{$line['item_id']}].");
            }

            $item = $items[$line['item_id']];
            [$itemUnitId, $conversionFactor] = static::resolveItemUnit($item, $line['item_unit_id'] ?? null);

            $calculatorLines[] = [
                'quantity' => $line['quantity'],
                'rate' => $line['rate'],
                'discount' => $line['discount'] ?? '0',
                'discount_type' => $line['discount_type'] ?? 'flat',
                'vatable' => $item->is_vatable,
                'conversion_factor' => $conversionFactor,
            ];

            // Bonus/free quantity (audit section 3 "Sales"): extra pieces
            // handed over at no charge alongside the paid quantity.
            // Deliberately kept OUT of $calculatorLines above - the money
            // side (revenue, VAT, discounts) is computed on the paid
            // quantity only; only the stock movement sees the bonus
            // (persistLines()/assertStockAvailable() below).
            $bonusQuantity = Quantity::of($line['bonus_quantity'] ?? '0');

            if ($bonusQuantity->isNegative()) {
                throw new InvalidArgumentException('Bonus quantity cannot be negative.');
            }

            $preparedLines[] = [
                'item' => $item,
                'item_unit_id' => $itemUnitId,
                'raw_discount' => $line['discount'] ?? '0',
                'bonus_quantity' => $bonusQuantity,
            ];
        }

        return [$calculatorLines, $preparedLines];
    }

    /**
     * Writes the SaleLine rows and one stock movement per stockable line.
     *
     * The stock movement always uses the calculator's `baseQuantity` (the
     * as-entered quantity times the line's unit conversion factor), so 2 "Box"
     * of 12 moves 24 base units while the money side keeps using the
     * as-entered quantity and rate.
     *
     * A perpetual line's movement is written with the cost perpetualCostByLine()
     * already computed (and voucherLines() already posted), never re-costed
     * here: re-costing would let the movement and the COGS line drift apart.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @param  array<int, Money>  $perpetualCosts  Keyed by line index, perpetual lines only.
     */
    private static function persistLines(self $sale, array $preparedLines, DocumentTotals $totals, int $storeId, string $date, array $perpetualCosts = []): void
    {
        foreach ($preparedLines as $index => $prepared) {
            /** @var LineTotals $line */
            $line = $totals->lines[$index];
            $item = $prepared['item'];
            $bonusQuantity = $prepared['bonus_quantity'];

            $saleLine = $sale->lines()->create([
                'item_id' => $item->id,
                'item_unit_id' => $prepared['item_unit_id'],
                'quantity' => $line->quantity,
                'bonus_quantity' => $bonusQuantity,
                'unit_conversion_factor' => $line->conversionFactor,
                'rate' => $line->rate,
                'discount' => $line->discountValue,
                'discount_type' => $line->discountType,
                'discount_amount' => $line->discountAmount,
                'vatable' => $line->vatable,
                'line_total' => $line->lineTotal,
            ]);

            if ($item->is_stockable) {
                // The bonus quantity leaves the shelf exactly like the paid
                // quantity does - it is real physical stock, just priced at
                // zero - so the stock movement moves both, converted to base
                // units by the same factor (audit section 3 "Sales").
                $bonusBaseQuantity = $bonusQuantity->multipliedBy($line->conversionFactor);

                if (isset($perpetualCosts[$index])) {
                    $item->recordStockMovement(
                        StockMovementType::Sale,
                        $line->baseQuantity->plus($bonusBaseQuantity),
                        $date,
                        $storeId,
                        $saleLine,
                        costValue: $perpetualCosts[$index],
                    );

                    continue;
                }

                $item->recordStockMovement(
                    StockMovementType::Sale,
                    $line->baseQuantity->plus($bonusBaseQuantity),
                    $date,
                    $storeId,
                    $saleLine,
                );
            }
        }
    }

    /**
     * The cost each perpetual line relieves from inventory (MC3/MC8), keyed by
     * line index. Trading and non-stockable lines get no entry at all, which
     * is what keeps a trading-only invoice's voucher byte-for-byte unchanged.
     *
     * Lines are costed per ITEM, not per line: the whole bill's quantity of
     * an item goes through PerpetualCosting::issueCost() once and the result
     * is split back across that item's lines by quantity with
     * Money::allocate(). Costing line by line against the same pre-sale
     * balance would miss issueCost()'s "selling the whole balance takes the
     * whole value" rule whenever two lines together empty the shelf, leaving
     * a stranded paisa of value against zero quantity. Bonus units leave the
     * shelf, so they are costed like the paid ones.
     *
     * A negative-quantity line (an in-bill adjustment) is refused for a
     * perpetual item: goods coming back must be costed at what they left at,
     * which only a sales return against the original bill knows.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @return array<int, Money>
     */
    private static function perpetualCostByLine(array $preparedLines, DocumentTotals $totals, string $date): array
    {
        /** @var array<int, array{item: Item, quantity: Quantity, lines: array<int, Quantity>}> $byItem */
        $byItem = [];

        foreach ($preparedLines as $index => $prepared) {
            /** @var Item $item */
            $item = $prepared['item'];

            if (! $item->is_stockable || ! $item->isPerpetual()) {
                continue;
            }

            /** @var LineTotals $line */
            $line = $totals->lines[$index];
            $baseQuantity = $line->baseQuantity->plus($prepared['bonus_quantity']->multipliedBy($line->conversionFactor));

            if ($baseQuantity->isNegative()) {
                throw new InvalidArgumentException("{$item->name} cannot be sold with a negative quantity. Record a sales return against the original bill instead.");
            }

            $byItem[$item->id] ??= ['item' => $item, 'quantity' => Quantity::zero(), 'lines' => []];
            $byItem[$item->id]['quantity'] = $byItem[$item->id]['quantity']->plus($baseQuantity);
            $byItem[$item->id]['lines'][$index] = $baseQuantity;
        }

        $costs = [];

        foreach ($byItem as $entry) {
            if (! $entry['quantity']->isPositive()) {
                foreach (array_keys($entry['lines']) as $index) {
                    $costs[$index] = Money::zero();
                }

                continue;
            }

            $itemCost = PerpetualCosting::issueCost($entry['item'], $entry['quantity'], $date);
            $shares = count($entry['lines']) === 1 ? [$itemCost] : $itemCost->allocate(array_values($entry['lines']));

            foreach (array_keys($entry['lines']) as $position => $index) {
                $costs[$index] = $shares[$position];
            }
        }

        ksort($costs);

        return $costs;
    }

    /**
     * The inventory-relief half of a sale's voucher (MC8): one Dr Cost of
     * Goods Sold (EXE10) for the whole perpetual cost, and one credit per
     * class account (AS12 Raw Material, AS14 Finished Goods) for its share.
     * Empty for a bill with no perpetual line, so nothing changes for trading
     * items and EXE10 is never even looked up for a tenant that does not
     * manufacture.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @param  array<int, Money>  $perpetualCosts
     * @return list<array{account_id: int, debit: string, credit: string, narration: string}>
     */
    private static function costOfGoodsSoldLines(array $preparedLines, array $perpetualCosts): array
    {
        $byAccount = [];

        foreach ($perpetualCosts as $index => $cost) {
            $accountId = $preparedLines[$index]['item']->inventoryAccountId();
            $byAccount[$accountId] = ($byAccount[$accountId] ?? Money::zero())->plus($cost);
        }

        $byAccount = array_filter($byAccount, static fn (Money $amount): bool => $amount->isPositive());

        if ($byAccount === []) {
            return [];
        }

        $zero = Money::zero()->toString();
        $lines = [[
            'account_id' => ManufacturingAccounts::id(ManufacturingAccounts::COGS),
            'debit' => Money::sum($byAccount)->toString(),
            'credit' => $zero,
            'narration' => 'Cost of goods sold',
        ]];

        foreach ($byAccount as $accountId => $amount) {
            $lines[] = ['account_id' => $accountId, 'debit' => $zero, 'credit' => $amount->toString(), 'narration' => 'Cost of goods sold'];
        }

        return $lines;
    }

    private static function resolveInvoiceType(Customer $customer, ?string $requested, CompanySetting $settings): string
    {
        $default = $settings->active_invoice_type ?? 'full';
        $requested = ($requested === '' || $requested === null) ? null : $requested;

        if ($default === 'pan') {
            return 'pan';
        }

        // Company setting "ABIT + Full Tax" ('both'): the cashier picks full or
        // abbreviated per sale, and 'both' itself is never a storable type.
        if ($default === 'both' && ! in_array($customer->invoicing_mode, ['full', 'abbreviated', 'both'], true)) {
            if ($requested !== null && ! in_array($requested, ['full', 'abbreviated'], true)) {
                throw new InvalidArgumentException('Choose either a full or an abbreviated tax invoice.');
            }

            return $requested ?? 'full';
        }

        return match ($customer->invoicing_mode) {
            'full' => match (true) {
                $requested !== null && $requested !== 'full' => throw new InvalidArgumentException('This customer only accepts full tax invoices.'),
                default => 'full',
            },
            'abbreviated' => match (true) {
                $requested !== null && $requested !== 'abbreviated' => throw new InvalidArgumentException('This customer only accepts abbreviated tax invoices.'),
                default => 'abbreviated',
            },
            'both' => match (true) {
                $requested !== null && ! in_array($requested, ['full', 'abbreviated'], true) => throw new InvalidArgumentException('This customer only accepts full or abbreviated tax invoices.'),
                default => $requested ?? (in_array($default, ['full', 'abbreviated'], true) ? $default : 'full'),
            },
            default => $requested ?? $default,
        };
    }

    /**
     * An abbreviated tax invoice may not be issued for a bill above Rs 10,000
     * - until now that ceiling was only a printed note on the PDF, with
     * nothing stopping the bill being issued (audit P1).
     */
    private static function assertAbbreviatedCeiling(string $invoiceType, Money $total): void
    {
        if ($invoiceType === 'abbreviated' && $total->isGreaterThan(Money::of(self::ABBREVIATED_INVOICE_CEILING))) {
            throw new InvalidArgumentException('Use a full tax invoice above Rs 10,000.');
        }
    }

    /**
     * PAN invoices get their own gapless series (VoucherType::SalePan) rather
     * than sharing the full-invoice sequence and only differing by printed
     * prefix, which is how each printed series ended up with gaps (P0-15).
     */
    private static function voucherTypeFor(string $invoiceType): VoucherType
    {
        return match ($invoiceType) {
            'abbreviated' => VoucherType::SaleAbbreviated,
            'pan' => VoucherType::SalePan,
            default => VoucherType::Sale,
        };
    }

    /**
     * The invoice number stored on the row and printed forever after. Exactly
     * the `{prefix}-{voucher_number}` format the PDF derived on the fly until
     * now, so bills posted before this change reprint identically - the
     * difference is that changing the prefix in Settings no longer rewrites
     * the number on an already-issued invoice (C7).
     */
    private static function invoiceNumberFor(string $invoiceType, JournalVoucher $voucher, CompanySetting $settings): string
    {
        $prefix = match ($invoiceType) {
            'abbreviated' => $settings->sale_abbreviated_prefix,
            'pan' => $settings->sale_pan_prefix,
            default => $settings->sale_full_prefix,
        };

        return $voucher->printedNumber((string) $prefix);
    }

    /**
     * What goes in the `discount` column: the raw percentage the user typed
     * when the type is 'percentage' (so the bill can print "5%"), or the flat
     * rupee amount otherwise. Both come back from the calculator already
     * validated and normalised.
     *
     * @param  array<string, mixed>  $data
     */
    private static function storedHeaderDiscount(array $data, DocumentTotals $totals): Money
    {
        return ($data['discount_type'] ?? 'flat') === 'percentage'
            ? Money::of($data['discount'] ?? '0')
            : $totals->headerDiscount;
    }

    /**
     * Locks the bill's stockable items and enforces negative stock; only the
     * check is skipped when the tenant has opted into overselling via
     * CompanySetting::allow_negative_stock. That opt-out covers trading items
     * only: raw material and finished goods are always checked, store-scoped
     * and aggregated per item, by PerpetualStockGuard (M08b).
     *
     * Item::lockForStockOut() locks the item rows in ascending id order before
     * anything is read (C10), so two terminals selling the last unit at the
     * same moment serialise instead of both passing the check (audit P1
     * "Negative-stock check reads without a lock"). The lock is taken with
     * negative stock allowed too: it is what keeps this sale's items ahead
     * of the fiscal year in the posting lock order, instead of being taken
     * in line order by the line inserts (flags PUR-21). Quantities are
     * compared exactly as Quantity values: the old float comparison rejected
     * valid operations and printed errors like "0.19999999999999998".
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     */
    private static function assertStockAvailable(array $preparedLines, DocumentTotals $totals, int $storeId, CompanySetting $settings, string $saleDate): void
    {
        $requestedByItem = [];

        foreach ($preparedLines as $index => $prepared) {
            $item = $prepared['item'];

            if (! $item->is_stockable) {
                continue;
            }

            $line = $totals->lines[$index];
            $bonusBaseQuantity = $prepared['bonus_quantity']->multipliedBy($line->conversionFactor);

            // Several lines can name the same item; the caps are checked
            // against the whole bill's demand, not line by line. Bonus units
            // leave the shelf too (audit section 3 "Sales"), so they count
            // against available stock exactly like the paid quantity.
            $requestedByItem[$item->id] = ($requestedByItem[$item->id] ?? Quantity::zero())
                ->plus($line->baseQuantity)
                ->plus($bonusBaseQuantity);
        }

        if ($requestedByItem === []) {
            return;
        }

        $locked = Item::lockForStockOut(array_keys($requestedByItem))->keyBy('id');

        // Raw material and finished goods never go negative, whatever the
        // overselling setting says: their moving average is meaningless at
        // zero or below (M08b). Trading items are skipped by the guard.
        PerpetualStockGuard::assertCanTakeOut($locked, $requestedByItem, $storeId, $saleDate);

        if ($settings->allow_negative_stock) {
            return;
        }

        $shortages = [];

        foreach ($requestedByItem as $itemId => $requested) {
            $item = $locked[$itemId];
            // The least stock on any day from the sale date onwards, not
            // today's: a back-dated sale must not drive a later day negative
            // (flags G-05). For a sale dated today this is today's stock.
            $available = $item->lowestStockFrom($saleDate, $storeId);

            if ($available->isLessThan($requested)) {
                $shortages[] = "{$item->name} (available {$available->formatQuantity()}, requested {$requested->formatQuantity()})";
            }
        }

        if ($shortages !== []) {
            throw new InvalidArgumentException('Insufficient stock for: '.implode(', ', $shortages));
        }
    }

    /**
     * Soft sanity guard only (not a hard business rule, per design) - catches
     * an obvious data-entry mistake (e.g. an extra digit) without blocking a
     * legitimate high-commission scenario.
     *
     * @param  array<string, mixed>  $data
     */
    private static function validatedCommission(array $data, Money $total): Money
    {
        $commission = Money::of($data['commission_amount'] ?? '0');

        if ($commission->isNegative()) {
            throw new InvalidArgumentException('Commission amount cannot be negative.');
        }

        // A commission is owed to someone: with no agent it would sit on the
        // sale with nobody to pay it to (flags G-15).
        if ($commission->isPositive() && empty($data['agent_id'])) {
            throw new InvalidArgumentException('Choose the sales agent the commission is for.');
        }

        if ($commission->isPositive() && $total->isPositive() && $commission->isGreaterThan($total->multipliedBy(5))) {
            throw new InvalidArgumentException('Commission amount is implausibly large relative to the sale total.');
        }

        return $commission;
    }

    /**
     * Resolves the payment mode's cash/bank split. A partial payment must add
     * up to the settlement due to the paisa: the old `abs(diff) > 0.01`
     * tolerance accepted a one-paisa mismatch and left it on the customer's
     * ledger forever (audit P0-4).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: Money|null, 2: Money|null, 3: int|null}
     */
    private static function resolvePayment(array $data, Money $settlementDue): array
    {
        $paymentMode = $data['payment_mode'];
        $bankAccountId = $data['bank_account_id'] ?? null;

        if (in_array($paymentMode, ['bank', 'partial'], true) && ! $bankAccountId) {
            throw new InvalidArgumentException('A bank account is required for bank or partial payment.');
        }

        $cashAmount = Money::ofNullable($data['cash_amount'] ?? null);
        $bankAmount = Money::ofNullable($data['bank_amount'] ?? null);

        if ($paymentMode === 'partial') {
            DocumentCalculator::assertExactSplit(
                $settlementDue,
                $cashAmount ?? Money::zero(),
                $bankAmount ?? Money::zero(),
            );
        }

        return [$paymentMode, $cashAmount, $bankAmount, $bankAccountId];
    }

    /**
     * Revenue grouped by which account it belongs to (audit section 3
     * "Sales", "service revenue"): an item with its own posting account
     * (`items.account_id`, the same field T08 gave the purchase side, per
     * `Item::account()`'s docblock) credits that account instead of the
     * default Sales Revenue account (`INI20`) - a service item ("Repair
     * Service Income", say) then shows up on its own ledger rather than
     * mixed into general merchandise sales.
     *
     * The header discount is removed from the whole document, not per line,
     * so it has to be allocated back across the lines (same largest-
     * remainder rule as C3 step 4) before grouping - otherwise the sum of
     * the per-account credits would overstate revenue by the discount and
     * the voucher would not balance. `Money::allocate()` refuses a negative
     * weight, which a negative-quantity in-bill adjustment line would be, so
     * that (rare) combination falls back to the single INI20 credit this
     * class always used before this feature existed rather than throwing.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @return array<int, Money> keyed by account_id, zero entries dropped
     */
    private static function revenueByAccount(array $preparedLines, DocumentTotals $totals, int $fallbackAccountId): array
    {
        $hasDistinctAccounts = false;
        $hasNegativeLine = false;

        foreach ($preparedLines as $prepared) {
            if ($prepared['item']->account_id !== null) {
                $hasDistinctAccounts = true;
            }
        }

        $lineTotals = [];

        foreach ($totals->lines as $line) {
            $lineTotals[] = $line->lineTotal;

            if ($line->lineTotal->isNegative()) {
                $hasNegativeLine = true;
            }
        }

        if (! $hasDistinctAccounts || $hasNegativeLine) {
            $revenue = $totals->taxableAmount->plus($totals->nontaxableAmount);

            return $revenue->isZero() ? [] : [$fallbackAccountId => $revenue];
        }

        $discount = $totals->headerDiscount;
        $netPerLine = $discount->isZero() ? $lineTotals : array_map(
            static fn (Money $line, Money $share): Money => $line->minus($share),
            $lineTotals,
            $discount->allocate($lineTotals),
        );

        $byAccount = [];

        foreach ($preparedLines as $index => $prepared) {
            $accountId = $prepared['item']->account_id ?? $fallbackAccountId;
            $byAccount[$accountId] = ($byAccount[$accountId] ?? Money::zero())->plus($netPerLine[$index]);
        }

        return array_filter($byAccount, static fn (Money $amount): bool => ! $amount->isZero());
    }

    /**
     * The money side of the sale, unchanged in structure from before this
     * rewrite (the audit verified the account choices as correct) - only the
     * amounts differ, now exact Money strings rather than rounded floats.
     * Perpetual lines append the COGS pair last (costOfGoodsSoldLines()), so
     * the money-side lines keep their order.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @param  array<int, Money>  $perpetualCosts
     * @return array<int, array{account_id: int, debit: string, credit: string, narration: string}>
     */
    private static function voucherLines(
        Customer $customer,
        DocumentTotals $totals,
        array $preparedLines,
        string $paymentMode,
        ?Money $cashAmount,
        ?Money $bankAmount,
        ?int $bankAccountId,
        ?int $tdsAccountId,
        ?Agent $agent,
        Money $commissionAmount,
        array $perpetualCosts = [],
    ): array {
        $zero = Money::zero()->toString();
        $voucherLines = [];

        $voucherLines[] = ['account_id' => $customer->account_id, 'debit' => $totals->total->toString(), 'credit' => $zero, 'narration' => 'Sale total'];

        $salesAccountId = Account::where('code', 'INI20')->firstOrFail()->id;

        foreach (static::revenueByAccount($preparedLines, $totals, $salesAccountId) as $accountId => $amount) {
            $voucherLines[] = ['account_id' => $accountId, 'debit' => $zero, 'credit' => $amount->toString(), 'narration' => 'Sales revenue'];
        }

        // The customer leg above already carries Round Off inside `total`;
        // INI31 takes the other side (+ credits it, - debits it).
        if ($roundOffLine = RoundOffPosting::line($totals->roundOff, creditWhenPositive: true)) {
            $voucherLines[] = $roundOffLine;
        }

        if ($totals->vatAmount->isPositive()) {
            $vatPayableId = Account::where('code', 'LIA20')->firstOrFail()->id;
            $voucherLines[] = ['account_id' => $vatPayableId, 'debit' => $zero, 'credit' => $totals->vatAmount->toString(), 'narration' => 'VAT payable'];
        }

        if ($totals->tdsAmount->isPositive()) {
            $voucherLines[] = ['account_id' => $tdsAccountId, 'debit' => $totals->tdsAmount->toString(), 'credit' => $zero, 'narration' => 'TDS withheld'];
            $voucherLines[] = ['account_id' => $customer->account_id, 'debit' => $zero, 'credit' => $totals->tdsAmount->toString(), 'narration' => 'TDS withheld'];
        }

        // Commission is a real expense the business owes the agent, not a
        // customer-side adjustment like TDS above - posted as two extra, fully
        // independent lines rather than netted against the customer's
        // settlement amount.
        if ($agent && $commissionAmount->isPositive()) {
            $commissionExpenseId = Account::where('code', 'EXE22')->firstOrFail()->id;
            $voucherLines[] = ['account_id' => $commissionExpenseId, 'debit' => $commissionAmount->toString(), 'credit' => $zero, 'narration' => 'Sales commission'];
            $voucherLines[] = ['account_id' => $agent->account_id, 'debit' => $zero, 'credit' => $commissionAmount->toString(), 'narration' => 'Commission payable to agent'];
        }

        if ($paymentMode !== 'credit') {
            $cashAccountId = Account::where('code', 'AS1')->firstOrFail()->id;
            $settlementDue = $totals->settlementDue;

            if ($paymentMode === 'cash') {
                $voucherLines[] = ['account_id' => $cashAccountId, 'debit' => $settlementDue->toString(), 'credit' => $zero, 'narration' => 'Cash received'];
            } elseif ($paymentMode === 'bank') {
                $voucherLines[] = ['account_id' => $bankAccountId, 'debit' => $settlementDue->toString(), 'credit' => $zero, 'narration' => 'Bank receipt'];
            } else {
                if ($cashAmount && $cashAmount->isPositive()) {
                    $voucherLines[] = ['account_id' => $cashAccountId, 'debit' => $cashAmount->toString(), 'credit' => $zero, 'narration' => 'Cash received'];
                }
                if ($bankAmount && $bankAmount->isPositive()) {
                    $voucherLines[] = ['account_id' => $bankAccountId, 'debit' => $bankAmount->toString(), 'credit' => $zero, 'narration' => 'Bank receipt'];
                }
            }

            $voucherLines[] = ['account_id' => $customer->account_id, 'debit' => $zero, 'credit' => $settlementDue->toString(), 'narration' => 'Settlement'];
        }

        array_push($voucherLines, ...static::costOfGoodsSoldLines($preparedLines, $perpetualCosts));

        return $voucherLines;
    }

    /**
     * Resolves a line's optional item_unit_id against the item's already-
     * loaded `units` relation, returning [item_unit_id, conversion_factor].
     * A null/missing item_unit_id resolves to [null, Quantity 1] - the item's
     * own base unit, with a conversion factor that's a pure no-op - so every
     * existing caller that never sends item_unit_id gets byte-for-byte the
     * same behavior as before this feature existed.
     *
     * @return array{0: int|null, 1: Quantity}
     */
    private static function resolveItemUnit(Item $item, mixed $itemUnitId): array
    {
        if ($itemUnitId === null || $itemUnitId === '') {
            return [null, Quantity::of(1)];
        }

        $itemUnit = $item->units->firstWhere('id', (int) $itemUnitId);

        if (! $itemUnit) {
            throw new InvalidArgumentException("Unit [{$itemUnitId}] does not belong to item [{$item->id}].");
        }

        return [$itemUnit->id, Quantity::of($itemUnit->conversion_factor)];
    }

    /**
     * Full-invoice cancellation only (no partial-line returns in this pass).
     *
     * Per CONTRACTS C5: everything happens inside one transaction, the sale
     * row and its blockers are re-read with lockForUpdate() and re-checked
     * there (so a double click or two users cannot both pass the status check
     * - audit P0-16), and the reversal goes through JournalVoucher::reverse(),
     * which posts it in the dedicated Reversal series. That is what stops a
     * cancellation from consuming an invoice number and leaving a permanent
     * gap in the printed series (P0-15), and what refuses to cancel a bill
     * whose fiscal year has already been filed and closed.
     *
     * Stock movements this sale generated are flagged cancelled rather than
     * reversed with inverse rows, matching how every other module in this app
     * undoes a stock effect.
     *
     * A perpetual line needs nothing extra (MC8): its COGS pair sits in the
     * sale's own voucher, so the reversal mirrors it (Dr AS12/AS14, Cr EXE10)
     * and the cancelled movement drops its `cost_value` out of the
     * subledger, keeping P1 intact.
     */
    public function cancel(User $actor, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required to cancel a sale.');
        }

        if (mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('The cancellation reason may not be longer than 500 characters.');
        }

        DB::transaction(function () use ($actor, $reason) {
            /** @var self $sale */
            $sale = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                throw new InvalidArgumentException('This sale has already been cancelled.');
            }

            // A 'rejected' return request never posted anything real, so it
            // must not block cancellation (same reasoning as excluding
            // 'cancelled'); a 'pending' one deliberately still blocks - it
            // represents a live decision someone still has to make against
            // this exact sale.
            //
            // Blockers are read outside the branch access scope (plan 12,
            // section 5.7): a restricted canceller must not be able to miss a
            // live return or a receipt filed in a branch they cannot see, and
            // cancel a bill that is still returned against or paid.
            if (BranchContext::unrestricted(fn () => SaleReturnLine::whereIn('sale_line_id', $sale->lines()->pluck('id'))
                ->whereHas('salesReturn', fn ($query) => $query->whereNotIn('status', ['cancelled', 'rejected']))
                ->exists())) {
                throw new InvalidArgumentException('Cannot cancel a sale that has partial returns against it.');
            }

            if (BranchContext::unrestricted(fn () => $sale->receiptAllocations()
                ->whereHas('receipt', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists())) {
                throw new InvalidArgumentException('Cannot cancel a sale that has a payment received against it.');
            }

            // The reversal stays in the sale's branch: reverse() keeps the
            // original's origin branch and every line's branch, and still
            // checks that the actor may post there.
            $reversal = JournalVoucher::reverse(
                BranchContext::unrestricted(fn () => $sale->journalVoucher()->firstOrFail()),
                $actor,
                "Cancellation of sale {$sale->invoice_number}: {$reason}",
            );

            ItemStockMovement::query()
                ->where('reference_type', (new SaleLine)->getMorphClass())
                ->whereIn('reference_id', $sale->lines()->pluck('id'))
                ->update(['cancelled' => true]);

            $sale->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'reversal_journal_voucher_id' => $reversal->id,
            ]);

            $this->setRawAttributes($sale->getAttributes(), true);
        });
    }

    /**
     * Turns a calculator failure into the same InvalidArgumentException shape
     * every caller of post() already handles, while keeping the machine
     * `reason` code available for the controller's 422 mapping (C8).
     */
    public static function billingReason(InvalidArgumentException $exception): ?string
    {
        return $exception instanceof BillingException ? $exception->reason : null;
    }
}
