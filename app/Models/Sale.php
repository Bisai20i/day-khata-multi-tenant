<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Enums\FiscalYearStatus;
use App\Enums\StockMovementType;
use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\GuardsAgainstDeletion;
use App\Support\Billing\BillingException;
use App\Support\Billing\DocumentCalculator;
use App\Support\Billing\DocumentTotals;
use App\Support\Billing\LineTotals;
use App\Support\Billing\MasterBillSync;
use App\Support\Billing\RoundOffPosting;
use App\Support\Branches\BranchContext;
use App\Support\Branches\DocumentBranch;
use App\Support\Cbms\CbmsDispatcher;
use App\Support\Inventory\PerpetualCosting;
use App\Support\Inventory\PerpetualStockGuard;
use App\Support\Manufacturing\ManufacturingAccounts;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\NepaliCalendar;
use App\Support\SettlementNarration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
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
    'project_id', 'edited_at', 'edited_by', 'edit_count', 'replaces_sale_id', 'is_export',
])]
class Sale extends Model
{
    use BelongsToBranch;
    use GuardsAgainstDeletion;

    /** An abbreviated tax invoice may not be issued above this value (IRD rule). */
    private const ABBREVIATED_INVOICE_CEILING = '10000.00';

    /**
     * An issued sale invoice is never hard-deleted (IRD e-billing rule
     * 6(kha)/6(ta)); a mistake is undone by cancel() or a sales return, both
     * of which keep the row.
     *
     * Every sale this app writes is issued at birth: post() creates it with
     * status 'posted' and an invoice number in one step, the column defaults
     * to 'posted', and cancel() only moves it to 'cancelled' (still a legal
     * record). There is no draft sale today. So the check fails closed: the
     * only deletable row would be one explicitly stored as status 'draft'
     * that never received an invoice number - a state reserved for a future
     * draft feature, which must keep that pair of conditions true.
     *
     * Reads the persisted values (getRawOriginal), so editing status or
     * invoice_number in memory cannot unlock a delete.
     */
    public function isDeletionForbidden(): bool
    {
        return ! ($this->getRawOriginal('status') === 'draft'
            && $this->getRawOriginal('invoice_number') === null);
    }

    public function deletionForbiddenMessage(): string
    {
        return 'Sale '.($this->getRawOriginal('invoice_number') ?? '#'.$this->getKey()).' has been issued and can never be deleted. Cancel it or record a sales return instead.';
    }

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
            'replaces_sale_id' => 'integer',
            'is_export' => 'boolean',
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
     * The user who last edited this bill through amend(), or null if it was
     * never edited.
     *
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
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
     * Every recorded print of this bill (original and copies).
     *
     * @return MorphMany<PrintLog, $this>
     */
    public function printLogs(): MorphMany
    {
        return $this->morphMany(PrintLog::class, 'printable');
    }

    /**
     * The printed bill this one replaces (IRD correction flow: a
     * 'correction' credit note against the original, then this new bill).
     *
     * @return BelongsTo<Sale, $this>
     */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'replaces_sale_id');
    }

    /**
     * The bill issued to replace this one, if any (at most one: the column
     * is unique).
     *
     * @return HasOne<Sale, $this>
     */
    public function replacement(): HasOne
    {
        return $this->hasOne(Sale::class, 'replaces_sale_id');
    }

    /**
     * Whether this bill has been issued to the customer: it has been printed
     * at least once (a PrintLog row exists), or sent to the IRD.
     *
     * A list that needs this for many rows should preload it with
     * `withExists('printLogs as is_printed')`; the preloaded attribute is
     * used when present, so the check costs no query per row. Otherwise one
     * exists() query on print_logs. Locked re-reads (cancel(), amend()) never
     * carry the attribute, so they always read the table.
     */
    public function isFinalized(): bool
    {
        if (array_key_exists('is_printed', $this->getAttributes())) {
            $printed = (bool) $this->getAttributes()['is_printed'];
        } else {
            $printed = PrintLog::query()
                ->where('printable_type', $this->getMorphClass())
                ->where('printable_id', $this->getKey())
                ->exists();
        }

        return $printed || $this->isSentToIrd();
    }

    /**
     * This bill's IRD CBMS log, if it was ever queued (at most one: the
     * column is unique).
     *
     * @return HasOne<CbmsInvoiceLog, $this>
     */
    public function cbmsInvoiceLog(): HasOne
    {
        return $this->hasOne(CbmsInvoiceLog::class);
    }

    /**
     * Whether this bill has been reported to the IRD's CBMS: its log is
     * 'sent'. A bill sent to the IRD is finalized even if it was never
     * printed. A bill with no log (CBMS off, or not queued yet) is not sent.
     *
     * Same preload rule as isFinalized(): a list can add
     * `withExists(['cbmsInvoiceLog as is_sent_to_ird' => fn ($q) => $q->where('status', 'sent')])`
     * or eager-load `cbmsInvoiceLog`, and no query runs per row. Otherwise
     * one exists() query on cbms_invoice_logs.
     */
    protected function isSentToIrd(): bool
    {
        if (array_key_exists('is_sent_to_ird', $this->getAttributes())) {
            return (bool) $this->getAttributes()['is_sent_to_ird'];
        }

        if ($this->relationLoaded('cbmsInvoiceLog')) {
            return $this->cbmsInvoiceLog?->status === CbmsInvoiceLog::STATUS_SENT;
        }

        return CbmsInvoiceLog::query()
            ->where('sale_id', $this->getKey())
            ->where('status', CbmsInvoiceLog::STATUS_SENT)
            ->exists();
    }

    /**
     * Refuse an edit or cancel while the bill's CBMS send is in flight (log
     * 'syncing'): the send already read the figures, so changing them now
     * would report the old amounts to IRD. Call it on the row locked by
     * amend()/cancel(); the send service reads the sale under the same lock,
     * so a claim that races an edit waits for it instead.
     *
     * @throws InvalidArgumentException
     */
    protected function assertNotBeingReportedToIrd(): void
    {
        $inFlight = CbmsInvoiceLog::query()
            ->where('sale_id', $this->getKey())
            ->where('status', CbmsInvoiceLog::STATUS_SYNCING)
            ->exists();

        if ($inFlight) {
            throw new InvalidArgumentException('This bill is being reported to the IRD right now. Try again in a minute.');
        }
    }

    /**
     * The IRD "print locks the bill" rule (plan ird.md, section 4): with IRD
     * e-billing mode on, an issued bill can no longer be edited or cancelled
     * directly - only corrected or cancelled through a credit note. Always
     * false with IRD mode off, so nothing changes for other tenants.
     */
    public function isIrdLocked(): bool
    {
        return CompanySetting::irdModeEnabled() && $this->isFinalized();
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
     * The export (zero-rated) sales amount of this bill, as an exact Money
     * string: the whole `nontaxable_amount` when the bill is an export sale
     * (IRD decision D5; issue() forced every line non-taxable, so VAT is 0),
     * else '0.00'. Reports and CBMS read export sales through this one place.
     */
    public function exportAmount(): string
    {
        return $this->is_export
            ? Money::of($this->nontaxable_amount ?? '0')->toString()
            : Money::zero()->toString();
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
     * `replaces_sale_id` (optional) links a replacement bill to the printed
     * bill it corrects in the IRD correction flow; see
     * validatedReplacedSaleId() for what is checked.
     *
     * `is_export` (optional, default false) marks an export sale (IRD
     * decision D5): a zero-rated sale, forced non-taxable exactly like a PAN
     * bill, so VAT is 0 and the whole amount lands in `nontaxable_amount`.
     * Only allowed on a full tax invoice; see resolveExportFlag().
     *
     * @param  array{customer_id: int, chalani_number?: string|null, date: string, payment_mode: string, bank_account_id?: int|null, discount?: string|float, discount_type?: string, cash_amount?: string|float|null, bank_amount?: string|float|null, tds_account_id?: int|null, tds_amount?: string|float, round_off?: string|float|null, agent_id?: int|null, commission_amount?: string|float, narration?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, expected_total?: string|null, replaces_sale_id?: int|null, is_export?: bool|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, discount?: string|float, discount_type?: string}>  $lines
     */
    public static function post(array $data, array $lines, User $actor): self
    {
        return DB::transaction(fn () => static::issue($data, $lines, $actor));
    }

    /**
     * Why this bill cannot be edited right now, as plain English sentences;
     * an empty array means amend() may go ahead. A superset of cancel()'s
     * blockers, because an edit is a cancellation plus a re-issue:
     *
     * - a cancelled bill (or one whose voucher is missing or already
     *   reversed) has nothing left to edit;
     * - a live return or a pending return request is a decision someone
     *   still has to make against these exact lines;
     * - a cancelled or rejected return still holds a foreign key on the
     *   lines (sale_return_lines.sale_line_id, restrictOnDelete), and an
     *   edit replaces the lines, so it blocks too;
     * - a live receipt allocation settles this exact total;
     * - a bill of a fiscal year that is no longer Open cannot be reversed
     *   (JournalVoucher::reverse() refuses it, and a sale only ever posts
     *   into the open year), so it is corrected with a return instead;
     * - with IRD e-billing mode on, a bill that has been printed (issued to
     *   the customer) is locked (isIrdLocked()): it is corrected with a
     *   credit note and a replacement bill, or cancelled with a credit note.
     *   amend() re-runs this under the row lock, so the lock holds there too.
     *
     * Read outside the branch access scope, exactly as cancel() does (plan
     * 12, section 5.7): a return or receipt filed in a branch the editor
     * cannot see must still block the edit.
     *
     * @return list<string>
     */
    public function editBlockers(): array
    {
        if ($this->status === 'cancelled') {
            return ['This sale has been cancelled.'];
        }

        $blockers = [];

        if ($this->status !== 'posted') {
            $blockers[] = 'Only a posted sale can be edited.';
        }

        if ($this->isIrdLocked()) {
            $blockers[] = 'This invoice has been printed and issued under IRD e-billing rules, so it cannot be edited. Correct it with a credit note and a replacement bill, or cancel it with a credit note.';
        }

        return BranchContext::unrestricted(function () use ($blockers): array {
            $voucherStatus = $this->journal_voucher_id === null
                ? null
                : JournalVoucher::query()->whereKey($this->journal_voucher_id)->value('status');

            if ($voucherStatus !== 'posted') {
                $blockers[] = 'This sale\'s journal voucher is missing or has already been reversed.';
            }

            $lineIds = $this->lines()->pluck('id');

            $returnStatuses = SalesReturn::query()
                ->where(fn ($query) => $query
                    ->where('sale_id', $this->getKey())
                    ->orWhereIn('id', SaleReturnLine::query()->whereIn('sale_line_id', $lineIds)->select('sales_return_id')))
                ->pluck('status');

            if ($returnStatuses->contains(fn ($status): bool => ! in_array($status, ['cancelled', 'rejected'], true))) {
                $blockers[] = 'This sale has a sales return or a pending return request against it.';
            } elseif ($returnStatuses->isNotEmpty()) {
                $blockers[] = 'A cancelled or rejected sales return still refers to this sale\'s lines, so they cannot be replaced.';
            }

            if ($this->receiptAllocations()
                ->whereHas('receipt', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists()) {
                $blockers[] = 'This sale has a payment received against it.';
            }

            $fiscalYear = FiscalYear::query()->find($this->fiscal_year_id ?? JournalVoucher::query()->whereKey($this->journal_voucher_id)->value('fiscal_year_id'));

            if ($fiscalYear === null || $fiscalYear->status !== FiscalYearStatus::Open) {
                $name = $fiscalYear?->name ?? 'an unknown fiscal year';
                $blockers[] = "This sale belongs to {$name}, which is not the open fiscal year. Record a sales return in the current year instead.";
            }

            // The reversal is dated today and the repost keeps the bill's
            // date, so a bill from an earlier month would leave the VAT
            // month it was filed in unreconciled. Corrected with a return.
            if ($this->date !== null && ! NepaliCalendar::isCurrentBsMonth($this->date)) {
                $blockers[] = 'This sale is dated in an earlier month, and editing it would change a month that may already be filed. Record a sales return instead.';
            }

            return $blockers;
        });
    }

    /**
     * Edits a posted bill in place of the customer's copy: reverse & repost
     * under the SAME invoice number (no gap, no second number issued).
     *
     * One transaction, CONTRACTS C5 style: the sale row is re-read with
     * lockForUpdate() and editBlockers() re-checked under that lock (receipts
     * and returns lock this same row before touching it, so neither can slip
     * in between the check and the repost). Then issue() runs the exact
     * calculation path post() uses - DocumentCalculator, the tenant VAT rate,
     * PAN forcing, stock checks, perpetual costing, payment split, commission
     * and TDS - with three differences:
     *
     * - the old voucher is reversed (JournalVoucher::reverse(), Reversal
     *   series) and the old lines and their stock movements are removed
     *   BEFORE the stock check, so the bill's own previous quantity is back
     *   on the shelf and not counted twice (retireForAmendment());
     * - invoice_number, invoice_type, created_by and created_at are kept, and
     *   so is the buyer snapshot while the customer is unchanged
     *   (buyerSnapshot()); the invoice type cannot change on an edit, and
     *   the branch is the original's (DocumentBranch::inherited());
     * - the replacement voucher posts as VoucherType::SaleAmendment, never in
     *   the sale series, because a sale-series voucher would claim a new invoice
     *   number that no bill carries - exactly the printed-series hole C7 and
     *   P0-15 exist to prevent (see issue()).
     *
     * The superseded voucher and its reversal stay in the ledger with their
     * narrations; the row gains edited_at/edited_by/edit_count, and an
     * 'edited' ActivityLog row keeps the previous header and lines.
     *
     * @param  array<string, mixed>  $data  Same shape as post()'s $data, plus `edit_count`: the count the
     *                                      edit form was opened at; a different count on the locked row is refused.
     *                                      `is_export` replaces the bill's export flag when sent, and is kept when absent.
     * @param  array<int, array<string, mixed>>  $lines  Same shape as post()'s $lines.
     *
     * @throws InvalidArgumentException When a blocker applies, the form is stale, or the new content is invalid.
     */
    public function amend(array $data, array $lines, User $actor): self
    {
        $amended = DB::transaction(function () use ($data, $lines, $actor) {
            /** @var self $sale */
            $sale = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if (($blockers = $sale->editBlockers()) !== []) {
                throw new InvalidArgumentException('This sale cannot be edited. '.implode(' ', $blockers));
            }

            $sale->assertNotBeingReportedToIrd();

            // The new date must be in the current month too, for the same
            // reason editBlockers() refuses an earlier-month bill.
            if (isset($data['date']) && ! NepaliCalendar::isCurrentBsMonth($data['date'])) {
                throw new InvalidArgumentException('An edited sale must be dated in the current month. To change an earlier month, record a sales return instead.');
            }

            // Stale-form guard: the edit form sends back the edit_count it
            // was opened at (SaleController requires it). Compared against
            // the locked row, before anything is reversed, so a second
            // editor's older form cannot silently overwrite the first edit.
            if (array_key_exists('edit_count', $data) && (int) $data['edit_count'] !== (int) $sale->edit_count) {
                throw new InvalidArgumentException('This bill was changed by someone else after you opened it. Reload the page and try again.');
            }

            $before = $sale->amendmentSnapshot();
            $previousVoucherId = $sale->journal_voucher_id;

            $amended = static::issue($data, $lines, $actor, $sale);

            ActivityLog::create([
                'user_id' => $actor->id,
                'action' => 'edited',
                'subject_type' => $amended->getMorphClass(),
                'subject_id' => $amended->getKey(),
                'description' => mb_substr("Sale #{$amended->getKey()} ({$amended->invoice_number}) edited", 0, 255),
                'changes' => [
                    'before' => $before,
                    'superseded_journal_voucher_id' => $previousVoucherId,
                    'reversal_journal_voucher_id' => BranchContext::unrestricted(fn () => JournalVoucher::query()->where('reversal_of_id', $previousVoucherId)->value('id')),
                    'journal_voucher_id' => $amended->journal_voucher_id,
                ],
            ]);

            return $amended;
        });

        $this->setRawAttributes($amended->getAttributes(), true);
        $this->unsetRelations();

        return $amended;
    }

    /**
     * The bill as it stood before an edit: header figures and every line,
     * as the exact decimal strings the casts return. Kept in the 'edited'
     * ActivityLog row because the old SaleLine rows are removed by the edit.
     *
     * @return array<string, mixed>
     */
    private function amendmentSnapshot(): array
    {
        return [
            'invoice_type' => $this->invoice_type,
            'is_export' => (bool) $this->is_export,
            'branch_id' => $this->branch_id,
            'fiscal_year_id' => $this->fiscal_year_id,
            'customer_id' => $this->customer_id,
            'buyer_name' => $this->buyer_name,
            'buyer_pan' => $this->buyer_pan,
            'buyer_address' => $this->buyer_address,
            'date' => $this->date?->format('Y-m-d'),
            'store_id' => $this->store_id,
            'project_id' => $this->project_id,
            'payment_mode' => $this->payment_mode,
            'bank_account_id' => $this->bank_account_id,
            'cash_amount' => $this->cash_amount,
            'bank_amount' => $this->bank_amount,
            'discount' => $this->discount,
            'discount_type' => $this->discount_type,
            'discount_amount' => $this->discount_amount,
            'taxable_amount' => $this->taxable_amount,
            'nontaxable_amount' => $this->nontaxable_amount,
            'vat_rate' => $this->vat_rate,
            'vat_amount' => $this->vat_amount,
            'round_off' => $this->round_off,
            'total' => $this->total,
            'tds_account_id' => $this->tds_account_id,
            'tds_amount' => $this->tds_amount,
            'agent_id' => $this->agent_id,
            'commission_amount' => $this->commission_amount,
            'chalani_number' => $this->chalani_number,
            'narration' => $this->narration,
            'lines' => $this->lines()->orderBy('id')->get()->map(fn (SaleLine $line): array => [
                'item_id' => $line->item_id,
                'item_unit_id' => $line->item_unit_id,
                'quantity' => $line->quantity,
                'bonus_quantity' => $line->bonus_quantity,
                'unit_conversion_factor' => $line->unit_conversion_factor,
                'rate' => $line->rate,
                'discount' => $line->discount,
                'discount_type' => $line->discount_type,
                'discount_amount' => $line->discount_amount,
                'vatable' => $line->vatable,
                'line_total' => $line->line_total,
            ])->all(),
        ];
    }

    /**
     * The one posting path behind post() (a new bill) and amend() (an edit
     * of $amending). Runs inside the caller's transaction.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function issue(array $data, array $lines, User $actor, ?self $amending = null): self
    {
        $settings = CompanySetting::current();
        // A new bill may name the bill it replaces (IRD correction flow); an
        // edit never changes the link, so the key is ignored on an amend and
        // the row keeps its own value.
        $replacesSaleId = $amending === null ? static::validatedReplacedSaleId($data['replaces_sale_id'] ?? null) : null;
        $customer = Customer::findOrFail($data['customer_id']);
        $invoiceType = $amending !== null
            ? static::lockedInvoiceType($amending, $customer, $data['invoice_type'] ?? null)
            : static::resolveInvoiceType($customer, $data['invoice_type'] ?? null, $settings);
        $isExport = static::resolveExportFlag($data, $invoiceType, $amending);
        // Branch and store together (plan 12, I5/I6): the requested
        // branch, else the store's, else the actor's posting branch; the
        // store defaults inside that branch. The voucher below and the
        // row are filed under this same branch. An edited bill stays in its
        // own branch (a different one is refused); its store may change only
        // to another store of that branch.
        $placement = $amending !== null
            ? DocumentBranch::inherited(
                $actor,
                (int) $amending->branch_id,
                $amending->store_id !== null ? (int) $amending->store_id : null,
                $data['branch_id'] ?? null,
                $data['store_id'] ?? null,
            )
            : DocumentBranch::forStoreDocument($actor, $data['branch_id'] ?? null, $data['store_id'] ?? null, $settings);
        $storeId = $placement->requireStoreId();

        $items = Item::with('units')->whereIn('id', collect($lines)->pluck('item_id'))->get()->keyBy('id');

        [$calculatorLines, $preparedLines] = static::prepareLines($lines, $items);

        $totals = DocumentCalculator::calculate($calculatorLines, [
            'vat_rate' => $settings->default_vat_rate,
            'discount' => $data['discount'] ?? '0',
            'discount_type' => $data['discount_type'] ?? 'flat',
            'tds_amount' => $data['tds_amount'] ?? '0',
            'round_off' => $settings->effectiveRoundOff($data['round_off'] ?? null),
            // A PAN bill and an export (zero-rated, IRD D5) bill both carry no VAT.
            'force_non_taxable' => $invoiceType === 'pan' || $isExport,
            'expected_total' => $data['expected_total'] ?? null,
        ]);

        static::assertAbbreviatedCeiling($invoiceType, $totals->total);

        $commissionAmount = static::validatedCommission($data, $totals->total);
        $agentId = $data['agent_id'] ?? null;
        $agent = $agentId ? Agent::findOrFail($agentId) : null;

        $saleDate = CarbonImmutable::parse($data['date'])->toDateString();

        if ($amending !== null) {
            static::retireForAmendment($amending, $preparedLines, $actor);
        }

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

        $baseNarration = $data['narration'] ?? "Sale to {$customer->name}";
        $keptInvoiceNumber = $amending !== null ? ($amending->invoice_number ?? "Sale #{$amending->getKey()}") : null;

        $voucher = JournalVoucher::post(
            [
                // An edit reposts in its own SaleAmendment series: a
                // sale-series voucher would claim the next invoice number,
                // which no bill would ever carry (the edited bill keeps its
                // own), and leave a hole in the printed series (C7, P0-15);
                // a Journal voucher would read as a manual journal in party
                // summaries and the Cancelled Documents report.
                'voucher_type' => $amending !== null ? VoucherType::SaleAmendment->value : static::voucherTypeFor($invoiceType)->value,
                'date' => $data['date'],
                'narration' => $keptInvoiceNumber !== null ? mb_substr("Edited sale {$keptInvoiceNumber}: {$baseNarration}", 0, 255) : $baseNarration,
                'branch_id' => $placement->branchId,
                'project_id' => $projectId,
                // An edit may keep the project the bill was already posted
                // to even if it has been completed or put on hold since
                // (SaleController::storeRules() accepts it the same way).
                'allow_inactive_project' => $amending !== null && JournalVoucher::isSameProject($projectId, $amending->project_id),
            ],
            static::voucherLines($customer, $totals, $preparedLines, $paymentMode, $cashAmount, $bankAmount, $bankAccountId, $tdsAccountId, $agent, $commissionAmount, $perpetualCosts),
            $actor,
            // Every line of this voucher carries the same compact
            // narration (audit section 3 "Sales", "ledger narrations"), so
            // the customer's ledger reads "S-42 - Cash Settlement"
            // instead of a bare "Sale total"/"Settlement". The invoice
            // number comes from this voucher's own number (C7), so it is
            // resolved inside post() once that number exists; an edit
            // quotes the number the bill already carries.
            lineNarration: fn (JournalVoucher $voucher): string => SettlementNarration::line($keptInvoiceNumber ?? static::invoiceNumberFor($invoiceType, $voucher, $settings), $paymentMode),
        );

        $attributes = [
            'customer_id' => $customer->id,
            'agent_id' => $agentId,
            'commission_amount' => $commissionAmount,
            'store_id' => $storeId,
            'branch_id' => $placement->branchId,
            'project_id' => $projectId,
            'journal_voucher_id' => $voucher->id,
            'fiscal_year_id' => $voucher->fiscal_year_id,
            ...static::buyerSnapshot($customer, $amending),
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
            'is_export' => $isExport,
        ];

        if ($amending !== null) {
            $amending->update($attributes + [
                'edited_at' => now(),
                'edited_by' => $actor->id,
                'edit_count' => (int) $amending->edit_count + 1,
            ]);
            $sale = $amending;
        } else {
            $sale = static::create($attributes + [
                'invoice_number' => static::invoiceNumberFor($invoiceType, $voucher, $settings),
                'invoice_type' => $invoiceType,
                'status' => 'posted',
                'created_by' => $actor->id,
                'replaces_sale_id' => $replacesSaleId,
            ]);
        }

        static::persistLines($sale, $preparedLines, $totals, $storeId, $data['date'], $perpetualCosts);

        // Schedule 5 master bill: lines (and their discounts) exist only now,
        // so re-sync after the observer's earlier header-only pass. Covers
        // both post() and amend(), inside the posting transaction.
        app(MasterBillSync::class)->syncSale($sale);

        // IRD CBMS: queue the bill's log; never throws, sends after commit.
        if ($amending === null) {
            app(CbmsDispatcher::class)->invoiceIssued($sale);
        } else {
            app(CbmsDispatcher::class)->invoiceAmended($sale);
        }

        return $sale;
    }

    /**
     * The bill a new bill replaces, validated: it must exist, still be
     * posted, and not already be replaced. Its row is locked (the correction
     * flow has normally locked it already; re-locking inside the same
     * transaction is a no-op), so two replacements cannot both pass; the
     * unique index on `sales.replaces_sale_id` is the backstop. Read outside
     * the branch access scope: this is an integrity check, the caller
     * authorises access to the original bill.
     */
    private static function validatedReplacedSaleId(mixed $replacesSaleId): ?int
    {
        if ($replacesSaleId === null || $replacesSaleId === '') {
            return null;
        }

        $replacesSaleId = (int) $replacesSaleId;

        return BranchContext::unrestricted(function () use ($replacesSaleId): int {
            $replaced = static::query()->whereKey($replacesSaleId)->lockForUpdate()->first();

            if ($replaced === null) {
                throw new InvalidArgumentException('The bill being replaced does not exist.');
            }

            if ($replaced->status !== 'posted') {
                throw new InvalidArgumentException('Only a posted bill can be replaced.');
            }

            if (static::query()->where('replaces_sale_id', $replacesSaleId)->exists()) {
                throw new InvalidArgumentException('This bill has already been replaced by another bill.');
            }

            return $replacesSaleId;
        });
    }

    /**
     * The invoice type an edited bill keeps. It was fixed when the bill was
     * issued (it picked the numbering series), so a different requested type
     * is refused rather than silently ignored. The company's current invoice
     * setting is deliberately not consulted: switching the company to PAN
     * later must not make every older full invoice uneditable. A changed
     * customer must still accept this type (their invoicing_mode).
     */
    private static function lockedInvoiceType(self $sale, Customer $customer, ?string $requested): string
    {
        $type = (string) $sale->invoice_type;

        if ($requested !== null && $requested !== '' && $requested !== $type) {
            throw new InvalidArgumentException('An issued bill keeps its invoice type. Cancel it and issue a new bill to change the type.');
        }

        if ((int) $customer->id !== (int) $sale->customer_id
            && in_array($type, ['full', 'abbreviated'], true)
            && in_array($customer->invoicing_mode, ['full', 'abbreviated'], true)
            && $customer->invoicing_mode !== $type) {
            throw new InvalidArgumentException("This customer only accepts {$customer->invoicing_mode} tax invoices.");
        }

        return $type;
    }

    /**
     * The buyer printed on the bill (C9). A new bill, or an edit that moves
     * the bill to a different customer, copies the customer as they are now.
     * An edit that keeps the customer keeps the buyer the bill was issued to:
     * re-copying would silently change the name, PAN or address on an
     * already-issued tax invoice whenever the customer master was edited
     * since.
     *
     * @return array{buyer_name: ?string, buyer_pan: ?string, buyer_address: ?string}
     */
    private static function buyerSnapshot(Customer $customer, ?self $amending): array
    {
        if ($amending !== null && (int) $amending->customer_id === (int) $customer->id) {
            return [
                'buyer_name' => $amending->buyer_name,
                'buyer_pan' => $amending->buyer_pan,
                'buyer_address' => $amending->buyer_address,
            ];
        }

        return [
            'buyer_name' => $customer->name,
            'buyer_pan' => $customer->tpin,
            'buyer_address' => $customer->address,
        ];
    }

    /**
     * Takes the bill's previous posting out of the books before amend()
     * reposts it, in the posting lock order Item::lockForStockOut()
     * documents (sale row - held by amend() - then items, then the fiscal
     * year): every stockable item of the old and the new lines is locked
     * first, then the old voucher is reversed, which takes the fiscal year.
     * Reversing first would hold the year while waiting for an item a
     * concurrent sale already holds while waiting for the year.
     *
     * The old lines and their stock movements are deleted, not flagged
     * cancelled and kept: lines are only ever read through sale_id, so a
     * kept line would be counted again by every report, print and return
     * screen; and a kept movement would point at a deleted line. The edit
     * blockers guarantee nothing else references these lines (a return of
     * any status blocks the edit), and a deleted movement leaves on-hand
     * quantity and perpetual cost_value exactly as a cancelled one does
     * (both are read with cancelled = false). The voucher reversal keeps the
     * money history; the 'edited' ActivityLog row keeps the old lines.
     *
     * @param  array<int, array<string, mixed>>  $preparedLines  The NEW lines.
     */
    private static function retireForAmendment(self $sale, array $preparedLines, User $actor): JournalVoucher
    {
        $oldLineIds = $sale->lines()->pluck('id')->all();
        $oldMovements = fn () => ItemStockMovement::query()
            ->where('reference_type', (new SaleLine)->getMorphClass())
            ->whereIn('reference_id', $oldLineIds);

        $newStockableItemIds = collect($preparedLines)
            ->filter(fn (array $prepared): bool => (bool) $prepared['item']->is_stockable)
            ->map(fn (array $prepared): int => (int) $prepared['item']->id);

        Item::lockForStockOut($newStockableItemIds->merge($oldMovements()->pluck('item_id'))->all());

        $reversal = JournalVoucher::reverse(
            BranchContext::unrestricted(fn () => $sale->journalVoucher()->firstOrFail()),
            $actor,
            'Edit of sale '.($sale->invoice_number ?? "#{$sale->getKey()}"),
        );

        $oldMovements()->delete();
        SaleLine::query()->whereKey($oldLineIds)->delete();

        return $reversal;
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
     * @param  array{customer_id: int, chalani_number?: string|null, date: string, payment_mode?: string|null, discount?: string|float, discount_type?: string, cash_amount?: string|float|null, bank_amount?: string|float|null, tds_amount?: string|float, narration?: string|null, is_export?: bool|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, discount?: string|float, discount_type?: string, bonus_quantity?: string|float|null}>  $lines
     */
    public static function estimate(array $data, array $lines): self
    {
        $settings = CompanySetting::current();
        $customer = Customer::findOrFail($data['customer_id']);
        $invoiceType = static::resolveInvoiceType($customer, $data['invoice_type'] ?? null, $settings);
        $isExport = static::resolveExportFlag($data, $invoiceType, null);

        $items = Item::with('units')->whereIn('id', collect($lines)->pluck('item_id'))->get()->keyBy('id');

        [$calculatorLines, $preparedLines] = static::prepareLines($lines, $items);

        $totals = DocumentCalculator::calculate($calculatorLines, [
            'vat_rate' => $settings->default_vat_rate,
            'discount' => $data['discount'] ?? '0',
            'discount_type' => $data['discount_type'] ?? 'flat',
            'tds_amount' => $data['tds_amount'] ?? '0',
            'round_off' => $settings->effectiveRoundOff($data['round_off'] ?? null),
            'force_non_taxable' => $invoiceType === 'pan' || $isExport,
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
            'is_export' => $isExport,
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

    /**
     * Whether the bill is an export (zero-rated) sale, IRD decision D5.
     *
     * Read from `$data['is_export']` (any boolean-like value); an edit that
     * does not send the key keeps the flag the bill already has. Only a full
     * tax invoice ('full', as resolved server-side) may be an export sale:
     * the flag is refused on an abbreviated or PAN bill rather than silently
     * dropped.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException When an export sale is requested on a bill that is not a full tax invoice.
     */
    private static function resolveExportFlag(array $data, string $invoiceType, ?self $amending): bool
    {
        $isExport = ($data['is_export'] ?? null) !== null
            ? filter_var($data['is_export'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
            : ($amending !== null && (bool) $amending->is_export);

        if ($isExport && $invoiceType !== 'full') {
            throw new InvalidArgumentException('Only a full tax invoice can be marked as an export sale.');
        }

        return $isExport;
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
     *
     * With IRD e-billing mode on (CompanySetting::irdModeEnabled()), checked
     * on the locked row after the already-cancelled check: a bill that has
     * been printed (isFinalized()) cannot be cancelled directly - it is
     * cancelled by issuing a credit note - and the trimmed reason must be at
     * least 10 characters. The blank and 500-character checks run first, as
     * before. With IRD mode off nothing changes.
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

            $sale->assertNotBeingReportedToIrd();

            if (CompanySetting::irdModeEnabled()) {
                if ($sale->isFinalized()) {
                    throw new InvalidArgumentException('This invoice has been printed and issued under IRD e-billing rules, so it cannot be cancelled directly. Cancel it by issuing a credit note.');
                }

                if (mb_strlen($reason) < 10) {
                    throw new InvalidArgumentException('The cancellation reason must be at least 10 characters.');
                }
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
