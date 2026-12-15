<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Enums\StockMovementType;
use App\Enums\VoucherType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\GuardsAgainstDeletion;
use App\Support\Billing\DocumentCalculator;
use App\Support\Billing\LineTotals;
use App\Support\Billing\RoundOffPosting;
use App\Support\Branches\BranchAccounts;
use App\Support\Branches\BranchContext;
use App\Support\Branches\DocumentBranch;
use App\Support\Cbms\CbmsDispatcher;
use App\Support\ClosedFiscalYearGuard;
use App\Support\Inventory\PerpetualCosting;
use App\Support\Inventory\PerpetualStockGuard;
use App\Support\Manufacturing\ManufacturingAccounts;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\SettlementNarration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A partial-line credit note against a prior Sale - the customer returned
 * some (not necessarily all) quantity from one or more of the original
 * sale's lines. Reverses only the revenue/VAT side proportional to what was
 * returned and credits the customer's account (a credit note reduces what
 * they owe, or creates a credit balance if the sale was already settled in
 * cash/bank), optionally followed by an immediate cash/bank refund voucher
 * if `refund_account_id` is supplied (see post()'s docblock).
 *
 * Stock: unlike Sale::cancel() (which flags existing movements cancelled),
 * a partial return can't flag a whole original movement since only part of
 * its quantity came back - so this WRITES a new inverse StockMovementType::
 * SaleReturn movement (direction +1, goods physically return to stock) per
 * returned line, in BASE units (return quantity x the original line's
 * `unit_conversion_factor`): returning 1 Box of an item sold in Boxes of 12
 * puts 12 base units back, not 1 (audit P0-12).
 *
 * Perpetual items (MC1, MC8) also put their cost back into inventory in the
 * SAME credit-note voucher: Dr the item's class account (AS12/AS14) / Cr Cost
 * of Goods Sold (EXE10), at exactly the `cost_value` written on the return
 * movement. A linked return is costed at the original sale movement's cost,
 * pro-rated by quantity (linkedReturnCost()); an unlinked return, having no
 * sale movement to point at, at PerpetualCosting::issueCost(). Trading items
 * add no line, exactly as before.
 *
 * Amounts (CONTRACTS C6, audit P0-3). Nothing here ever re-derives a value
 * by `line_total / quantity x returnQty`: that rounds twice, so returning a
 * 3-unit line worth 100.00 as 1 + 1 + 1 credited 99.99 and the missing
 * paisa hung on the customer forever. Instead every original line carries
 * three components - its value after the line AND header discount, its
 * share of the invoice VAT, its share of the invoice TDS - and a return
 * credits `component.multipliedByFraction(returnQty, lineQty)` of each,
 * EXCEPT the return that consumes a line's last remaining quantity, which
 * credits `component` minus everything already credited for that line. The
 * components themselves are split across lines with `Money::allocate()`, so
 * they sum back to the invoice exactly; the last-quantity rule then makes
 * the credits sum back to the components exactly. A return that completes
 * the whole invoice therefore reverses its VAT, TDS and Round Off to the paisa
 * (Round Off is a fourth component, allocated by net like TDS; the return's
 * share is inside its total and debits/credits INI31 in the credit note).
 *
 * Immutable once posted, EXCEPT via cancel() (see its own docblock) - same
 * append-only correction philosophy as every other voucher-backed document
 * in this app.
 *
 * `status` lifecycle: 'posted' (direct one-step post(), or a 'pending'
 * request() that was later approve()'d) -> 'cancelled' (reversed, see
 * cancel()). A `request()`'d return instead starts at 'pending' -> either
 * 'posted' (approve()) or 'rejected' (reject(), a dead end - a rejected
 * request never posts anything and is not itself cancellable). Only a
 * 'posted' return has any money, VAT, TDS or outstanding-balance effect
 * anywhere in the app (C6, audit P0-13); a 'pending' one reserves quantity
 * (so two requests cannot jointly over-return a line) and nothing else, and
 * is never titled or numbered as a credit note (C7). Kept as a plain string
 * rather than a backed enum (unlike Quotation's QuotationStatus) because
 * existing tests already assert this column as a raw string ('cancelled') -
 * changing the cast would break them for no behavioural gain.
 */
#[Fillable([
    'sale_id', 'customer_id', 'is_unlinked', 'journal_voucher_id', 'fiscal_year_id', 'credit_note_number',
    'date', 'store_id', 'reason', 'taxable_amount', 'nontaxable_amount', 'vat_amount', 'vat_rate', 'tds_amount',
    'round_off', 'total', 'status', 'refund_account_id', 'refund_cash_amount', 'refund_bank_amount', 'refund_journal_voucher_id',
    'rejection_reason', 'created_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'reversal_journal_voucher_id',
    'branch_id', 'project_id', 'credit_note_kind',
])]
class SalesReturn extends Model
{
    use BelongsToBranch;
    use GuardsAgainstDeletion;

    /**
     * A credit note that has been posted, cancelled or numbered is never
     * hard-deleted (IRD e-billing rule 6(kha)/6(ta)). Only a request that was
     * never numbered and is still pending or rejected can go; no code deletes
     * one today, so this is a backstop.
     */
    public function isDeletionForbidden(): bool
    {
        return ! (in_array($this->getRawOriginal('status'), ['pending', 'rejected'], true)
            && $this->getRawOriginal('credit_note_number') === null);
    }

    public function deletionForbiddenMessage(): string
    {
        return 'Credit note '.($this->getRawOriginal('credit_note_number') ?? '#'.$this->getKey()).' has been issued and can never be deleted. Cancel it instead.';
    }

    /**
     * The fallback credit-note series prefix, used only when the tenant has
     * no company settings row at all. It is the literal the print view used
     * before `company_settings.sale_return_prefix` existed, so a note issued
     * back then reprints with exactly the number it always carried (C7).
     */
    private const DEFAULT_CREDIT_NOTE_PREFIX = 'SR';

    /**
     * Statuses that reserve quantity against the original sale line, and
     * whose already-credited components the last-quantity rule subtracts.
     * A 'cancelled' or 'rejected' return frees both again.
     *
     * @var list<string>
     */
    private const ACTIVE_STATUSES = ['pending', 'posted'];

    /**
     * The two Current Asset subgroups this app's chart of accounts uses for
     * things that are not money, and out of which a refund therefore cannot
     * be paid: the parties themselves and stock on hand.
     *
     * @var list<string>
     */
    private const NON_MONEY_SUBGROUPS = ['Sundry Debtors', 'Stock'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'is_unlinked' => 'boolean',
            'taxable_amount' => Decimal::class.':2',
            'nontaxable_amount' => Decimal::class.':2',
            'vat_amount' => Decimal::class.':2',
            'vat_rate' => Decimal::class.':2',
            'tds_amount' => Decimal::class.':2',
            'round_off' => Decimal::class.':2',
            'total' => Decimal::class.':2',
            'refund_cash_amount' => Decimal::class.':2',
            'refund_bank_amount' => Decimal::class.':2',
            'cancelled_at' => 'datetime',
            'branch_id' => 'integer',
            'project_id' => 'integer',
        ];
    }

    /**
     * Null for an unlinked return (audit section 3 "Sales", "returns without
     * a bill") - see postUnlinked()'s docblock.
     *
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * Who this return credits when it has no parent Sale to derive that
     * from - null for a normal, linked return (read `sale->customer`
     * instead).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function journalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class);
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
    public function refundAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'refund_account_id');
    }

    /**
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function refundJournalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'refund_journal_voucher_id');
    }

    /**
     * @return BelongsTo<JournalVoucher, $this>
     */
    public function reversalJournalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'reversal_journal_voucher_id');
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
     * @return HasMany<SaleReturnLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * The project (cost centre) the credit note and its refund are tagged with.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Every recorded print of this credit note (original and copies). Only a
     * posted or cancelled note is ever logged: a pending or rejected request
     * prints as a request and never burns the note's "Original".
     *
     * @return MorphMany<PrintLog, $this>
     */
    public function printLogs(): MorphMany
    {
        return $this->morphMany(PrintLog::class, 'printable');
    }

    /**
     * Whether this credit note has been issued to the customer: printed at
     * least once (a PrintLog row exists), or reported to the IRD's CBMS (its
     * log is 'sent') - the same two tests Sale::isFinalized() applies to a
     * bill. Always reads the tables, so a locked re-read (cancel()) sees the
     * current state.
     */
    public function isFinalized(): bool
    {
        $printed = PrintLog::query()
            ->where('printable_type', $this->getMorphClass())
            ->where('printable_id', $this->getKey())
            ->exists();

        return $printed || CbmsInvoiceLog::query()
            ->where('sales_return_id', $this->getKey())
            ->where('status', CbmsInvoiceLog::STATUS_SENT)
            ->exists();
    }

    /**
     * What this document is called on screen and on paper. Only a return
     * that actually posted is a credit note with a number; a pending or
     * rejected request is neither (C7), which is why nothing may fall back
     * to the row id as a "number" here.
     */
    public function documentNumber(): string
    {
        if (! in_array($this->status, ['posted', 'cancelled'], true)) {
            return "Return request #{$this->id}";
        }

        if ($this->credit_note_number) {
            return $this->credit_note_number;
        }

        $prefix = static::creditNotePrefix();

        return $this->journalVoucher
            ? $this->journalVoucher->printedNumber($prefix)
            : "{$prefix}-{$this->id}";
    }

    /**
     * The credit-note series prefix an admin set on the Settings screen
     * (T03's `company_settings.sale_return_prefix`, default "SR"). Read here
     * rather than hardcoded, otherwise that screen's prefix-distinctness
     * check would be checking a value nothing uses.
     */
    private static function creditNotePrefix(): string
    {
        $prefix = trim((string) CompanySetting::current()->sale_return_prefix);

        return $prefix === '' ? self::DEFAULT_CREDIT_NOTE_PREFIX : $prefix;
    }

    /**
     * The number stored on a return the moment it posts: exactly the
     * `{prefix}-{voucher_number}` format the print view derived on the fly
     * before this column existed, so notes issued either side of this change
     * read identically. Changing the prefix in Settings from now on only
     * affects notes issued afterwards (C7).
     */
    private static function creditNoteNumberFor(JournalVoucher $voucher): string
    {
        return $voucher->printedNumber(static::creditNotePrefix());
    }

    /**
     * Posts a return immediately: one balanced credit-note voucher, one
     * inverse stock movement per line that moved stock on the way out, and
     * the optional cash/bank refund settlement.
     *
     * Voucher shape (unchanged from the original build, only the numbers
     * are now exact):
     * - debit Sales Account (INI20) with the returned net value,
     * - debit VAT Payable (LIA20) with the reversed VAT,
     * - credit the customer with `total - tdsShare`,
     * - credit the TDS account with `tdsShare`,
     * - if the sale posted an agent commission, debit the agent and credit
     *   Sales Commission (EXE22) with this return's pro-rated share of it
     *   (SAL-07, see commissionReversalLines()).
     * At sale time TDS was booked as `[debit tds_account, credit customer]`,
     * netting the receivable down to `total - tds`; reversing a share of it
     * the same way keeps the customer's ledger and `Sale::outstandingAmount()`
     * in step. The two credits always sum to the return's own `total`, so
     * the voucher balances whatever the share turns out to be.
     *
     * IRD correction flow keys (both optional): `credit_note_kind` stores
     * 'correction' or 'cancellation' on the note (null for an ordinary
     * return); `refund_full_credit` = true refunds the whole net customer
     * credit through the sale's own cash/bank split instead of the explicit
     * refund_* keys (see fullCreditRefund(); no effect on a credit sale).
     *
     * @param  array{sale_id: int, date: string, reason?: string|null, refund_account_id?: int|null, refund_cash_amount?: string|null, refund_bank_amount?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, expected_total?: string|null, credit_note_kind?: string|null, refund_full_credit?: bool}  $data
     * @param  array<int, array{sale_line_id: int, quantity: string|float}>  $lines
     */
    public static function post(array $data, array $lines, User $actor): self
    {
        return static::record($data, $lines, $actor, post: true);
    }

    /**
     * Requests a partial-line return WITHOUT posting anything yet - no
     * journal voucher, no stock movement, `journal_voucher_id` stays null.
     * Mirrors legacy day_khata's `sales_return_requests` intake queue
     * (`listreturnoutstockrequest`/`approveReturnRequest`/
     * `updateCancelResoanForSalesReturnRequest`) at the workflow level - a
     * request just sits pending until a second person approve()s or
     * reject()s it - but keeps this app's own real line-level detail (item +
     * sale_line_id + quantity via SaleReturnLine) rather than legacy's
     * single flattened item_id/quantity/"other_details" text fields, since
     * duplicating a second, thinner table would just re-import legacy's own
     * gap.
     *
     * The amounts are computed and stored here, exactly as post() computes
     * them, and approve() posts those stored numbers unchanged: the person
     * approving must see the same figures the requester was shown, and the
     * last-remaining-quantity rule (see the class docblock) already accounts
     * for a pending request's reserved quantity, so a later return can never
     * credit a paisa this one has claimed.
     *
     * @param  array{sale_id: int, date: string, reason?: string|null, refund_account_id?: int|null, refund_cash_amount?: string|null, refund_bank_amount?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, expected_total?: string|null, credit_note_kind?: string|null, refund_full_credit?: bool}  $data
     * @param  array<int, array{sale_line_id: int, quantity: string|float, bonus_quantity?: string|float}>  $lines
     */
    public static function request(array $data, array $lines, User $actor): self
    {
        return static::record($data, $lines, $actor, post: false);
    }

    /**
     * Shared body of post() and request(): everything except whether the
     * money side is written now or deferred to approve().
     *
     * @param  array{sale_id: int, date: string, reason?: string|null, refund_account_id?: int|null, refund_cash_amount?: string|null, refund_bank_amount?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, expected_total?: string|null, credit_note_kind?: string|null, refund_full_credit?: bool}  $data
     * @param  array<int, array{sale_line_id: int, quantity: string|float, bonus_quantity?: string|float}>  $lines
     */
    private static function record(array $data, array $lines, User $actor, bool $post): self
    {
        return DB::transaction(function () use ($data, $lines, $actor, $post) {
            $sale = Sale::whereKey($data['sale_id'])->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                throw new InvalidArgumentException(
                    $post
                        ? 'Cannot post a return against a cancelled sale.'
                        : 'Cannot request a return against a cancelled sale.'
                );
            }

            $date = static::validatedDate($data['date'], $sale, $actor);
            // A linked return lands in its sale's branch (plan 12, section
            // 5.4) and its goods come back into a store of that branch,
            // defaulting to the store the sale went out of.
            $placement = DocumentBranch::inherited($actor, (int) $sale->branch_id, $sale->store_id, $data['branch_id'] ?? null, $data['store_id'] ?? null);
            $storeId = $placement->requireStoreId();
            $refundAccountId = static::validatedRefundAccountId($data['refund_account_id'] ?? null);
            $refundCashAmount = static::validatedRefundSplitAmount($data['refund_cash_amount'] ?? null);
            $refundBankAmount = static::validatedRefundSplitAmount($data['refund_bank_amount'] ?? null);
            $creditNoteKind = static::validatedCreditNoteKind($data['credit_note_kind'] ?? null);
            // A linked return inherits its sale's project unless the request
            // names one (an explicit null clears it).
            $projectId = array_key_exists('project_id', $data)
                ? static::projectIdOrNull($data['project_id'])
                : static::projectIdOrNull($sale->project_id);

            $prepared = static::prepareLines($sale, $lines);

            static::assertComponentsSumToTotal($prepared['taxable'], $prepared['nontaxable'], $prepared['vat'], $prepared['roundOff'], $prepared['total']);

            if (isset($data['expected_total']) && $data['expected_total'] !== ''
                && ! $prepared['total']->isEqualTo(Money::of($data['expected_total']))) {
                throw new InvalidArgumentException('The credit note total changed. Please review it before saving.');
            }

            // Refund the whole credit back through the sale's own payment
            // split (IRD correction/cancellation flow), replacing any
            // explicit refund_* keys. Posting only: a pending request keeps
            // the explicit keys, if any.
            if ($post && ! empty($data['refund_full_credit'])
                && ($fullRefund = static::fullCreditRefund($sale, $prepared['total']->minus($prepared['tds']))) !== null) {
                [$refundAccountId, $refundCashAmount, $refundBankAmount] = $fullRefund;
            }

            // A pending request takes no fiscal year and moves no stock, so
            // only a posting needs its items ahead of the fiscal year.
            $costs = [];

            if ($post) {
                static::lockReturnedItems(array_map(
                    static fn (array $line): int => (int) $line['sale_line']->item_id,
                    array_filter($prepared['lines'], static fn (array $line): bool => $line['moves_stock'])
                ));

                // Costed under the item locks and before the credit note
                // takes the fiscal year, so the voucher and the movements
                // below carry the same figures (MC3/MC8).
                $costs = static::linkedReturnCosts($prepared['lines'], $date);
            }

            $voucher = $post
                ? static::postCreditNote($sale, $prepared, $date, $data['reason'] ?? null, $actor, $placement->branchId, static::inventoryReturnLines($prepared['lines'], $costs), $projectId)
                : null;

            if ($voucher !== null) {
                static::assertNotBeforeLatestCreditNote($voucher);
            }

            $salesReturn = static::create([
                'sale_id' => $sale->id,
                'journal_voucher_id' => $voucher?->id,
                'fiscal_year_id' => $voucher?->fiscal_year_id,
                'credit_note_number' => $voucher ? static::creditNoteNumberFor($voucher) : null,
                'date' => $date,
                'store_id' => $storeId,
                'branch_id' => $placement->branchId,
                'project_id' => $projectId,
                'reason' => $data['reason'] ?? null,
                'taxable_amount' => $prepared['taxable'],
                'nontaxable_amount' => $prepared['nontaxable'],
                'vat_amount' => $prepared['vat'],
                'tds_amount' => $prepared['tds'],
                'round_off' => $prepared['roundOff'],
                'total' => $prepared['total'],
                'status' => $post ? 'posted' : 'pending',
                'refund_account_id' => $refundAccountId,
                'refund_cash_amount' => $refundCashAmount,
                'refund_bank_amount' => $refundBankAmount,
                'credit_note_kind' => $creditNoteKind,
                'created_by' => $actor->id,
            ]);

            foreach ($prepared['lines'] as $index => $line) {
                $returnLine = $salesReturn->lines()->create([
                    'sale_line_id' => $line['sale_line']->id,
                    'quantity' => $line['quantity'],
                    'bonus_quantity' => $line['bonus_quantity'],
                    'rate' => $line['sale_line']->rate,
                    'line_total' => $line['net'],
                    'net_amount' => $line['net'],
                    'vat_amount' => $line['vat'],
                    'tds_amount' => $line['tds'],
                    'round_off' => $line['round_off'],
                ]);

                if ($post && $line['moves_stock']) {
                    static::recordReturnMovement($line, $returnLine, $date, $storeId, $costs[$index] ?? null);
                }
            }

            if ($post) {
                $sale->loadMissing('customer');
                static::postRefund($salesReturn, $sale->customer->account_id, $prepared['total']->minus($prepared['tds']), $date, $actor);

                // IRD CBMS: queue the credit note's log; never throws, sends after commit.
                app(CbmsDispatcher::class)->returnPosted($salesReturn);
            }

            return $salesReturn;
        });
    }

    /**
     * A return with no bill this system ever issued to point at (audit
     * section 3 "Sales", "returns without a bill"): a pre-cutover sale, a
     * walk-in who lost their receipt, a return against a paper invoice from
     * before this tenant went live. Each line names its item and an entered
     * rate directly - there is no SaleLine to inherit one from - and is
     * taxed at the company's CURRENT VAT rate (CompanySetting::
     * default_vat_rate), never a rate frozen on some other document. Shares
     * the same gapless credit-note series and `credit_note_number` format
     * as a linked return (C7) - on paper it is still the same kind of
     * document, so VAT books and the credit-note register read it exactly
     * like any other posted return.
     *
     * Deliberately simpler than a linked return: no header discount, no TDS
     * (there is no withholding relationship to reconstruct without a bill),
     * and no per-line VAT breakdown is stored (the document-level `vat_
     * amount` already carries the true total; a fabricated per-line split
     * would only ever be a display nicety). Always posts directly - there
     * is no original invoice for a later approve() to re-check quantities
     * against, so the request()/approve() workflow does not apply here.
     * Goods only ever move INTO stock on a return, so - unlike a sale -
     * there is no negative-stock check to make.
     *
     * `$nonTaxable` records the return the way a PAN sale is recorded: the
     * calculator's `force_non_taxable` zeroes the VAT rate and marks every
     * line non-taxable, so no VAT is reversed (no LIA20 debit), the whole
     * amount lands in `nontaxable_amount`, `vat_rate` is stored as 0 and
     * every return line is stored with `vatable` false.
     *
     * Refused outright with IRD e-billing mode on: a registered company must
     * issue every credit note against the invoice it corrects. Unlinked
     * returns recorded before the mode was switched on are untouched.
     *
     * @param  array{customer_id: int, date: string, reason?: string|null, store_id?: int|null, branch_id?: int|null, project_id?: int|null, refund_account_id?: int|null, refund_cash_amount?: string|null, refund_bank_amount?: string|null, expected_total?: string|null}  $data
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, bonus_quantity?: string|float}>  $lines
     */
    public static function postUnlinked(array $data, array $lines, User $actor, bool $nonTaxable = false): self
    {
        if (CompanySetting::irdModeEnabled()) {
            throw new InvalidArgumentException('Sales returns without an original invoice are not allowed for IRD e-billing registered companies. Issue the credit note against the original invoice.');
        }

        return DB::transaction(function () use ($data, $lines, $actor, $nonTaxable) {
            $customer = Customer::findOrFail($data['customer_id']);
            $date = static::validatedUnlinkedDate($data['date'], $actor);
            // No parent to inherit from: placed like a fresh sale.
            $placement = DocumentBranch::forStoreDocument($actor, $data['branch_id'] ?? null, $data['store_id'] ?? null);
            $storeId = $placement->requireStoreId();
            $refundAccountId = static::validatedRefundAccountId($data['refund_account_id'] ?? null);
            $refundCashAmount = static::validatedRefundSplitAmount($data['refund_cash_amount'] ?? null);
            $refundBankAmount = static::validatedRefundSplitAmount($data['refund_bank_amount'] ?? null);
            $projectId = static::projectIdOrNull($data['project_id'] ?? null);

            $settings = CompanySetting::current();
            $items = Item::with('units')->whereIn('id', collect($lines)->pluck('item_id'))->get()->keyBy('id');
            static::lockReturnedItems($items->filter(fn (Item $item): bool => (bool) $item->is_stockable)->keys()->all());

            [$calculatorLines, $preparedLines] = static::prepareUnlinkedLines($lines, $items);

            $totals = DocumentCalculator::calculate($calculatorLines, [
                'vat_rate' => $settings->default_vat_rate,
                'force_non_taxable' => $nonTaxable,
                'expected_total' => $data['expected_total'] ?? null,
            ]);

            static::assertComponentsSumToTotal($totals->taxableAmount, $totals->nontaxableAmount, $totals->vatAmount, $totals->roundOff, $totals->total);

            // Under the item locks taken above, before the voucher takes the
            // fiscal year (MC3/MC8).
            $costs = static::unlinkedReturnCosts($preparedLines, $totals->lines, $date);

            $voucherLines = [];
            $salesAccountId = Account::where('code', 'INI20')->firstOrFail()->id;

            $revenueEntries = array_map(
                static fn (array $prepared, LineTotals $line): array => ['item' => $prepared['item'], 'net' => $line->lineTotal],
                $preparedLines,
                $totals->lines,
            );

            foreach (static::revenueByAccount($revenueEntries, $salesAccountId) as $accountId => $amount) {
                $voucherLines[] = ['account_id' => $accountId, 'debit' => $amount->toString(), 'credit' => '0', 'narration' => 'Sales return'];
            }

            if ($totals->vatAmount->isPositive()) {
                $voucherLines[] = [
                    'account_id' => Account::where('code', 'LIA20')->firstOrFail()->id,
                    'debit' => $totals->vatAmount->toString(),
                    'credit' => '0',
                    'narration' => 'VAT reversed',
                ];
            }

            $voucherLines[] = [
                'account_id' => $customer->account_id,
                'debit' => '0',
                'credit' => $totals->total->toString(),
                'narration' => 'Sales return credit note',
            ];

            array_push($voucherLines, ...static::inventoryReturnLines($preparedLines, $costs));

            $voucher = JournalVoucher::post(
                [
                    'voucher_type' => VoucherType::SaleReturn->value,
                    'date' => $date,
                    'narration' => static::voucherNarration($data['reason'] ?? "Unlinked return from {$customer->name}"),
                    'branch_id' => $placement->branchId,
                    'project_id' => $projectId,
                ],
                $voucherLines,
                $actor,
                lineNarration: fn (JournalVoucher $voucher): string => SettlementNarration::line(static::creditNoteNumberFor($voucher), null),
            );

            // A no-op today (refused above in IRD mode), as for CBMS below.
            static::assertNotBeforeLatestCreditNote($voucher);

            $salesReturn = static::create([
                'sale_id' => null,
                'customer_id' => $customer->id,
                'is_unlinked' => true,
                'journal_voucher_id' => $voucher->id,
                'fiscal_year_id' => $voucher->fiscal_year_id,
                'credit_note_number' => static::creditNoteNumberFor($voucher),
                'date' => $date,
                'store_id' => $storeId,
                'branch_id' => $placement->branchId,
                'project_id' => $projectId,
                'reason' => $data['reason'] ?? null,
                'taxable_amount' => $totals->taxableAmount,
                'nontaxable_amount' => $totals->nontaxableAmount,
                'vat_amount' => $totals->vatAmount,
                'vat_rate' => $totals->vatRate,
                'tds_amount' => Money::zero(),
                'total' => $totals->total,
                'status' => 'posted',
                'refund_account_id' => $refundAccountId,
                'refund_cash_amount' => $refundCashAmount,
                'refund_bank_amount' => $refundBankAmount,
                'created_by' => $actor->id,
            ]);

            foreach ($preparedLines as $index => $prepared) {
                /** @var LineTotals $line */
                $line = $totals->lines[$index];
                $item = $prepared['item'];
                $bonusQuantity = $prepared['bonus_quantity'];

                $returnLine = $salesReturn->lines()->create([
                    'item_id' => $item->id,
                    'item_unit_id' => $prepared['item_unit_id'],
                    'unit_conversion_factor' => $line->conversionFactor,
                    'vatable' => $line->vatable,
                    'quantity' => $line->quantity,
                    'bonus_quantity' => $bonusQuantity,
                    'rate' => $line->rate,
                    'line_total' => $line->lineTotal,
                    'net_amount' => $line->lineTotal,
                    'vat_amount' => Money::zero(),
                    'tds_amount' => Money::zero(),
                ]);

                if ($item->is_stockable) {
                    $bonusBaseQuantity = $bonusQuantity->multipliedBy($line->conversionFactor);

                    if (isset($costs[$index])) {
                        $item->recordStockMovement(
                            StockMovementType::SaleReturn,
                            $line->baseQuantity->plus($bonusBaseQuantity),
                            $date,
                            $storeId,
                            $returnLine,
                            costValue: $costs[$index],
                        );

                        continue;
                    }

                    $item->recordStockMovement(
                        StockMovementType::SaleReturn,
                        $line->baseQuantity->plus($bonusBaseQuantity),
                        $date,
                        $storeId,
                        $returnLine,
                    );
                }
            }

            static::postRefund($salesReturn, $customer->account_id, $totals->total, $date, $actor);

            // IRD CBMS: a no-op today (refused above in IRD mode); kept so a
            // posted return is never missed if that rule changes.
            app(CbmsDispatcher::class)->returnPosted($salesReturn);

            return $salesReturn;
        });
    }

    /**
     * Turns an unlinked-return request's lines into calculator input plus
     * the item/unit context persistence needs afterwards - the same shape
     * Sale::prepareLines() builds, since an unlinked return is priced
     * exactly like a fresh sale of the same goods (just credited instead of
     * charged).
     *
     * @param  array<int, array{item_id: int, item_unit_id?: int|null, quantity: string|float, rate: string|float, bonus_quantity?: string|float}>  $lines
     * @param  Collection<int, Item>  $items
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private static function prepareUnlinkedLines(array $lines, $items): array
    {
        if ($lines === []) {
            throw new InvalidArgumentException('A return needs at least one line.');
        }

        $calculatorLines = [];
        $preparedLines = [];

        foreach ($lines as $line) {
            if (! $items->has($line['item_id'])) {
                throw new InvalidArgumentException("Unknown item [{$line['item_id']}].");
            }

            $item = $items[$line['item_id']];
            [$itemUnitId, $conversionFactor] = static::resolveUnlinkedItemUnit($item, $line['item_unit_id'] ?? null);

            $calculatorLines[] = [
                'quantity' => $line['quantity'],
                'rate' => $line['rate'],
                'vatable' => $item->is_vatable,
                'conversion_factor' => $conversionFactor,
            ];

            $bonusQuantity = Quantity::of($line['bonus_quantity'] ?? '0');

            if ($bonusQuantity->isNegative()) {
                throw new InvalidArgumentException('Bonus return quantity cannot be negative.');
            }

            $preparedLines[] = [
                'item' => $item,
                'item_unit_id' => $itemUnitId,
                'bonus_quantity' => $bonusQuantity,
            ];
        }

        return [$calculatorLines, $preparedLines];
    }

    /**
     * @return array{0: int|null, 1: Quantity}
     */
    private static function resolveUnlinkedItemUnit(Item $item, mixed $itemUnitId): array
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
     * An unlinked return is dated inside a fiscal year that is open (or
     * deliberately reopened for correction) - same guard every dated
     * posting in this app goes through (C4). There is no parent sale date
     * to compare against, unlike validatedDate() above.
     */
    private static function validatedUnlinkedDate(string $date, User $actor): string
    {
        $date = static::normalisedDate($date);
        ClosedFiscalYearGuard::assertDateInOpenYear($date, $actor);

        return $date;
    }

    /**
     * A return date as zero-padded Y-m-d, so it can be compared as a string
     * and stored as-is. Accepts a bare date ("2026-06-05", also unpadded
     * "2026-6-5") or one with a time part after a space or "T" (a date cast
     * serialised as "2026-06-05 00:00:00"), which is dropped. Anything else,
     * or an impossible calendar date such as 2026-02-30, is refused.
     *
     * @throws InvalidArgumentException
     */
    private static function normalisedDate(string $date): string
    {
        $datePart = preg_split('/[\sT]/', trim($date), 2)[0] ?? '';

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $datePart, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('The return date is not a valid date.');
        }

        return sprintf('%04d-%02d-%02d', (int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    /**
     * IRD e-billing (ird.md section 5): credit notes are issued in date
     * order within their series, so with the mode on a note may not be dated
     * earlier than the latest credit note already issued in the same fiscal
     * year and number series. Every credit note that ever took a number
     * counts, including one cancelled since: its number and date are still
     * on record. A note dated the same day as the latest one is fine.
     *
     * Run straight after $voucher (this note's SaleReturn voucher) is posted,
     * inside the same transaction. JournalVoucher::post() holds the fiscal
     * year row lock until commit, and every credit note posting in the year
     * takes that lock first, so no other note can be numbered in between;
     * the read is a locking read so MySQL returns the latest committed rows
     * rather than this transaction's older snapshot. Throwing here rolls the
     * voucher and its number back with everything else. With the mode off
     * this is a no-op.
     *
     * @throws InvalidArgumentException
     */
    private static function assertNotBeforeLatestCreditNote(JournalVoucher $voucher): void
    {
        if (! CompanySetting::irdModeEnabled()) {
            return;
        }

        $latest = DB::table('journal_vouchers')
            ->where('fiscal_year_id', $voucher->fiscal_year_id)
            ->where('voucher_type', VoucherType::SaleReturn->value)
            ->where('series_branch_id', $voucher->series_branch_id)
            ->where('id', '!=', $voucher->id)
            ->lockForUpdate()
            ->max('date');

        if ($latest === null) {
            return;
        }

        $latestDate = substr((string) $latest, 0, 10);
        $date = $voucher->date->format('Y-m-d');

        if ($date < $latestDate) {
            throw new InvalidArgumentException("Under IRD e-billing rules credit notes must be issued in date order: the latest credit note in this fiscal year is dated {$latestDate}, so this one cannot be dated earlier.");
        }
    }

    /**
     * Defensive guard run before a return is persisted or posted: the
     * credit note's components must add up to its total to the paisa. The
     * computations already build the total from these very parts, so this
     * never fires in practice; if it ever does, refusing the return beats
     * posting a voucher whose header and ledger disagree.
     */
    private static function assertComponentsSumToTotal(Money $taxable, Money $nontaxable, Money $vat, Money $roundOff, Money $total): void
    {
        $sum = $taxable->plus($nontaxable)->plus($vat)->plus($roundOff);

        if (! $sum->isEqualTo($total)) {
            throw new InvalidArgumentException(sprintf(
                'The credit note does not add up: taxable %s + non-taxable %s + VAT %s + round off %s = %s, but the total is %s.',
                $taxable->toString(),
                $nontaxable->toString(),
                $vat->toString(),
                $roundOff->toString(),
                $sum->toString(),
                $total->toString(),
            ));
        }
    }

    /**
     * Approves a 'pending' request(): NOW it posts, exactly what post()
     * itself does in one step for a direct return - a journal voucher, one
     * ItemStockMovement per line that moved stock on the way out, and the
     * optional refund voucher - using this row's own already-computed
     * amounts and already-persisted lines rather than recomputing them (see
     * request()'s docblock for why). Posts against the return's own
     * requested `date`, not "today", same as a direct post() would have.
     *
     * The quantity caps are re-checked here against current state, inside
     * the transaction and behind a row lock: between the request and this
     * approval another return may have posted, the sale may have been
     * cancelled, or a second approver may have clicked the same button
     * (audit P0-16).
     */
    public function approve(User $actor): self
    {
        return DB::transaction(function () use ($actor) {
            /** @var self $salesReturn */
            $salesReturn = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if ($salesReturn->status !== 'pending') {
                throw new InvalidArgumentException('Only a pending return request can be approved.');
            }

            $sale = Sale::whereKey($salesReturn->sale_id)->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                throw new InvalidArgumentException('Cannot approve a return against a cancelled sale.');
            }

            $date = $salesReturn->date->format('Y-m-d');
            ClosedFiscalYearGuard::assertDateInOpenYear($date, $actor);

            $storedLines = $salesReturn->lines()->with('saleLine.item')->orderBy('sale_line_id')->get();
            $salesReturn->assertQuantitiesStillAvailable($sale, $storedLines);

            $prepared = [
                'taxable' => Money::of($salesReturn->taxable_amount),
                'nontaxable' => Money::of($salesReturn->nontaxable_amount),
                'vat' => Money::of($salesReturn->vat_amount),
                'tds' => Money::of($salesReturn->tds_amount),
                'roundOff' => Money::of($salesReturn->round_off ?? '0'),
                'total' => Money::of($salesReturn->total),
                'lines' => $storedLines->map(fn (SaleReturnLine $line): array => [
                    'sale_line' => $line->saleLine,
                    'net' => Money::of($line->net_amount),
                ])->all(),
            ];

            static::assertComponentsSumToTotal($prepared['taxable'], $prepared['nontaxable'], $prepared['vat'], $prepared['roundOff'], $prepared['total']);

            $movedStock = static::saleLinesThatMovedStock($storedLines->pluck('sale_line_id')->all());
            static::lockReturnedItems($storedLines
                ->filter(fn (SaleReturnLine $line): bool => in_array($line->sale_line_id, $movedStock, true))
                ->map(fn (SaleReturnLine $line): int => (int) $line->saleLine->item_id)
                ->all());

            // Costed now, at approval, against the sale movement and the
            // returns posted by then: a pending request reserves quantity,
            // never cost, so it is priced exactly like a direct post() made
            // at this moment (MC8).
            $movementLines = $storedLines
                ->filter(fn (SaleReturnLine $line): bool => in_array($line->sale_line_id, $movedStock, true))
                ->mapWithKeys(fn (SaleReturnLine $line): array => [$line->id => [
                    'sale_line' => $line->saleLine,
                    'quantity' => Quantity::of($line->quantity),
                    'bonus_quantity' => Quantity::of($line->bonus_quantity ?? '0'),
                    'moves_stock' => true,
                ]])
                ->all();
            $costs = static::linkedReturnCosts($movementLines, $date);

            // Posted into the branch stored at request time, whoever
            // approves: approval never moves a return to another branch.
            $voucher = static::postCreditNote($sale, $prepared, $date, $salesReturn->reason, $actor, $salesReturn->branch_id, static::inventoryReturnLines($movementLines, $costs), static::projectIdOrNull($salesReturn->project_id), allowInactiveProject: true);

            // Checked at approval, when the note takes its number: a request
            // raised earlier may by now be older than a note issued since.
            static::assertNotBeforeLatestCreditNote($voucher);

            $salesReturn->update([
                'journal_voucher_id' => $voucher->id,
                'fiscal_year_id' => $voucher->fiscal_year_id,
                'credit_note_number' => static::creditNoteNumberFor($voucher),
                'status' => 'posted',
            ]);

            foreach ($storedLines as $line) {
                if (! in_array($line->sale_line_id, $movedStock, true)) {
                    continue;
                }

                static::recordReturnMovement(
                    $movementLines[$line->id],
                    $line,
                    $date,
                    $salesReturn->store_id,
                    $costs[$line->id] ?? null,
                );
            }

            $sale->loadMissing('customer');
            static::postRefund($salesReturn, $sale->customer->account_id, $prepared['total']->minus($prepared['tds']), $date, $actor, allowInactiveProject: true);

            // IRD CBMS: queue the approved credit note's log; never throws, sends after commit.
            app(CbmsDispatcher::class)->returnPosted($salesReturn);

            return $salesReturn->fresh();
        });
    }

    /**
     * Rejects a 'pending' request with a mandatory reason. Nothing was ever
     * posted for a pending request, so there is nothing to reverse - this
     * just records why and marks it a dead end (never itself cancellable,
     * never postable again), which also frees the quantity it was
     * reserving. Mirrors legacy's `updateCancelResoanForSalesReturnRequest`
     * (`is_request_accepted=2` + `reson_for_not_accept`), modernized to a
     * named status + column. The status is re-read under a lock so a
     * simultaneous approve() and reject() cannot both win (audit P0-16).
     */
    public function reject(string $reason): self
    {
        $reason = static::validatedReason($reason, 'reject a return request');

        return DB::transaction(function () use ($reason) {
            /** @var self $salesReturn */
            $salesReturn = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if ($salesReturn->status !== 'pending') {
                throw new InvalidArgumentException('Only a pending return request can be rejected.');
            }

            $salesReturn->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
            ]);

            $this->setRawAttributes($salesReturn->getAttributes(), true);

            return $this;
        });
    }

    /**
     * Reverses this return - and its refund settlement voucher, if one was
     * posted - through JournalVoucher::reverse(), which posts the mirrored
     * lines under VoucherType::Reversal. That type has its own gapless
     * series, so cancelling a credit note no longer burns a sales invoice
     * number (audit P0-15); the original vouchers are never edited.
     * Reversing both vouchers together matters when a refund was paid out:
     * reversing only the return would leave the customer's account looking
     * like they owe money again even though the refund cash already left.
     *
     * Only a 'posted' return has anything posted to reverse - a 'pending'
     * request or a 'rejected' one both guard here too (with their own clear
     * message) rather than falling through to journalVoucher()->firstOrFail()
     * and surfacing a confusing ModelNotFoundException instead.
     */
    public function cancel(User $actor, string $reason): void
    {
        $reason = static::validatedReason($reason, 'cancel a sales return');

        DB::transaction(function () use ($actor, $reason) {
            /** @var self $salesReturn */
            $salesReturn = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if ($salesReturn->status !== 'posted') {
                throw new InvalidArgumentException(match ($salesReturn->status) {
                    'cancelled' => 'This sales return has already been cancelled.',
                    'pending' => 'A pending return request cannot be cancelled - approve or reject it instead.',
                    'rejected' => 'A rejected return request cannot be cancelled - nothing was ever posted for it.',
                    default => 'Only a posted sales return can be cancelled.',
                });
            }

            static::assertCancellableUnderIrd($salesReturn);

            static::assertPerpetualStockRemovable($salesReturn);

            // Voucher lookups are unrestricted (plan 12, section 5.7): the
            // return's own voucher must be found whoever cancels; reverse()
            // itself still runs under the actor's access.
            $original = BranchContext::unrestricted(fn (): JournalVoucher => $salesReturn->journalVoucher()->firstOrFail());
            $reversal = JournalVoucher::reverse($original, $actor, static::voucherNarration("Cancellation of {$salesReturn->documentNumber()}: {$reason}"));

            if ($salesReturn->refund_journal_voucher_id) {
                $refundVoucher = BranchContext::unrestricted(
                    fn (): JournalVoucher => JournalVoucher::findOrFail($salesReturn->refund_journal_voucher_id)
                );

                JournalVoucher::reverse(
                    $refundVoucher,
                    $actor,
                    static::voucherNarration("Cancellation of the refund for {$salesReturn->documentNumber()}: {$reason}"),
                );
            }

            ItemStockMovement::query()
                ->where('reference_type', (new SaleReturnLine)->getMorphClass())
                ->whereIn('reference_id', $salesReturn->lines()->pluck('id'))
                ->update(['cancelled' => true]);

            $salesReturn->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'reversal_journal_voucher_id' => $reversal->id,
            ]);

            $this->setRawAttributes($salesReturn->getAttributes(), true);
        });
    }

    /**
     * IRD e-billing guard for cancel() (ird.md section 5): a credit note the
     * correction flow issued (`credit_note_kind` set, only ever by
     * SalesCorrectionService) is never cancelled, whatever the IRD-mode flag
     * says now - cancelling it would revive the original invoice and, for a
     * correction, count its revenue twice alongside the replacement, and
     * switching the mode off afterwards must not reopen that (ird.md 16.16
     * known gaps). With the mode on, neither is a credit note that has itself
     * been issued (isFinalized(): printed, or reported to the IRD's CBMS), nor
     * any credit note against an invoice that has already been issued
     * (Sale::isFinalized()); with it off, an ordinary credit note is
     * cancellable as before.
     *
     * The linked sale is read outside the branch access scope, as the rest
     * of this file does: the guard must apply whoever cancels.
     *
     * @throws InvalidArgumentException
     */
    private static function assertCancellableUnderIrd(self $salesReturn): void
    {
        if ($salesReturn->credit_note_kind !== null) {
            throw new InvalidArgumentException('This credit note was issued to correct or cancel an invoice under IRD e-billing rules and cannot be cancelled.');
        }

        if (! CompanySetting::irdModeEnabled()) {
            return;
        }

        if ($salesReturn->isFinalized()) {
            throw new InvalidArgumentException('This credit note has been printed or reported to the IRD, so it cannot be cancelled under IRD e-billing rules.');
        }

        if ($salesReturn->sale_id === null) {
            return;
        }

        $sale = BranchContext::unrestricted(fn (): ?Sale => Sale::query()->find($salesReturn->sale_id));

        if ($sale !== null && $sale->isFinalized()) {
            throw new InvalidArgumentException('A credit note against a printed invoice cannot be cancelled under IRD e-billing rules.');
        }
    }

    /**
     * What is still returnable on a sale, line by line, for the return form
     * and its live preview: the sale line with its item and unit, how much
     * has already been claimed by an active return, and the three C6
     * components plus what earlier returns already credited of each.
     *
     * The browser previews a credit with the very same rule the server
     * applies (fraction of the component, or the component minus what is
     * already credited when the line is being finished), so the number on
     * screen and the number posted cannot disagree - and the posted document
     * still renders stored server values, never this preview (C8).
     *
     * @return list<array{sale_line_id: int, item: string, unit: string, quantity: string, rate: string, returned: string, remaining: string, vatable: bool, net: string, vat: string, tds: string, round_off: string, credited_net: string, credited_vat: string, credited_tds: string, credited_round_off: string}>
     */
    public static function returnableLines(Sale $sale): array
    {
        $saleLines = $sale->lines()->with(['item:id,name,unit', 'itemUnit:id,name'])->orderBy('id')->get()->keyBy('id');

        if ($saleLines->isEmpty()) {
            return [];
        }

        $components = static::saleComponents($sale, $saleLines);
        $credited = static::alreadyCredited($saleLines->keys()->all());

        $lines = [];

        foreach ($saleLines as $saleLine) {
            // Negative lines are not returnable and are not offered (SAL-03).
            if (! isset($components[$saleLine->id])) {
                continue;
            }

            $quantity = Quantity::of($saleLine->quantity);
            $returned = $credited[$saleLine->id]['quantity'];
            $bonusQuantity = Quantity::of($saleLine->bonus_quantity ?? '0');
            $bonusReturned = $credited[$saleLine->id]['bonus_quantity'];

            $lines[] = [
                'sale_line_id' => $saleLine->id,
                'item' => $saleLine->item?->name ?? '',
                'unit' => $saleLine->itemUnit?->name ?? ($saleLine->item?->unit ?? ''),
                'quantity' => $quantity->toString(),
                'rate' => Quantity::of($saleLine->rate)->toString(),
                'returned' => $returned->toString(),
                'remaining' => $quantity->minus($returned)->toString(),
                // Bonus units (audit section 3 "Sales"): can be returned
                // alongside the paid quantity above, at zero value.
                'bonus_quantity' => $bonusQuantity->toString(),
                'bonus_returned' => $bonusReturned->toString(),
                'bonus_remaining' => $bonusQuantity->minus($bonusReturned)->toString(),
                'vatable' => (bool) $saleLine->vatable,
                'net' => $components[$saleLine->id]['net']->toString(),
                'vat' => $components[$saleLine->id]['vat']->toString(),
                'tds' => $components[$saleLine->id]['tds']->toString(),
                'round_off' => $components[$saleLine->id]['round_off']->toString(),
                'credited_net' => $credited[$saleLine->id]['net']->toString(),
                'credited_vat' => $credited[$saleLine->id]['vat']->toString(),
                'credited_tds' => $credited[$saleLine->id]['tds']->toString(),
                'credited_round_off' => $credited[$saleLine->id]['round_off']->toString(),
            ];
        }

        return $lines;
    }

    /**
     * The lines that credit EVERYTHING still returnable on $sale, ready to
     * pass to post() (IRD correction/cancellation credit note): one row per
     * sale line whose paid quantity is not yet fully claimed, for exactly
     * the remaining quantity, plus the remaining bonus units (never
     * negative). "Claimed" is what alreadyCredited() counts - posted AND
     * pending returns - the same figure prepareLines() caps against, so a
     * credit note built from these lines takes each line's last remainder
     * and credits the component minus everything already credited (C6).
     *
     * A negative line (SAL-03) is never returnable and is skipped, as in
     * returnableLines(); its value is already spread over the other lines.
     * A line whose paid quantity is fully returned is skipped even if bonus
     * units remain (a bonus-only return is out of scope, see prepareLines()).
     *
     * Call it inside the caller's transaction after locking the sale row;
     * record()/prepareLines() re-validate every quantity under the sale-line
     * locks anyway, so a stale answer can only be refused, never over-credit.
     *
     * @return list<array{sale_line_id: int, quantity: string, bonus_quantity: string}>
     *
     * @throws InvalidArgumentException When nothing is left to credit.
     */
    public static function fullCreditLines(Sale $sale): array
    {
        $saleLines = $sale->lines()->orderBy('id')->get()->keyBy('id');
        $components = $saleLines->isEmpty() ? [] : static::saleComponents($sale, $saleLines);
        $credited = static::alreadyCredited($saleLines->keys()->all());

        $lines = [];

        foreach ($saleLines as $saleLine) {
            if (! isset($components[$saleLine->id])) {
                continue;
            }

            $remaining = Quantity::of($saleLine->quantity)->minus($credited[$saleLine->id]['quantity']);

            if (! $remaining->isPositive()) {
                continue;
            }

            $bonusRemaining = Quantity::of($saleLine->bonus_quantity ?? '0')->minus($credited[$saleLine->id]['bonus_quantity']);

            $lines[] = [
                'sale_line_id' => (int) $saleLine->id,
                'quantity' => $remaining->toString(),
                'bonus_quantity' => ($bonusRemaining->isPositive() ? $bonusRemaining : Quantity::zero())->toString(),
            ];
        }

        if ($lines === []) {
            throw new InvalidArgumentException('Nothing on this invoice is left to credit.');
        }

        return $lines;
    }

    /**
     * Validates and prices every returned line against its original sale
     * line, and returns the document totals alongside.
     *
     * Duplicate rows for the same `sale_line_id` are summed before any cap
     * is checked (audit P0-14: `[{line 7, qty 5}, {line 7, qty 5}]` against
     * a 5-unit line used to credit 10), and the sale's lines are locked in
     * ascending id order so two concurrent returns cannot both pass the cap
     * (P0-16). Quantity comparisons are exact `Quantity` comparisons, never
     * a float with a 0.0001 tolerance (P0-4), so returning 0.3 - 0.1 - 0.2
     * of a 0.3 line lands exactly on zero and is accepted.
     *
     * @param  array<int, array{sale_line_id: int, quantity: string|float, bonus_quantity?: string|float}>  $lines
     * @param  int|null  $excludeReturnId  Ignore this return's own reserved quantity (re-validating an approval).
     * @return array{lines: list<array{sale_line: SaleLine, quantity: Quantity, bonus_quantity: Quantity, net: Money, vat: Money, tds: Money, round_off: Money, moves_stock: bool}>, taxable: Money, nontaxable: Money, vat: Money, tds: Money, roundOff: Money, total: Money}
     */
    private static function prepareLines(Sale $sale, array $lines, ?int $excludeReturnId = null): array
    {
        if ($lines === []) {
            throw new InvalidArgumentException('A return needs at least one line.');
        }

        $requested = [];
        $requestedBonus = [];

        foreach ($lines as $line) {
            $saleLineId = (int) $line['sale_line_id'];
            $quantity = Quantity::of($line['quantity']);

            if (! $quantity->isPositive()) {
                throw new InvalidArgumentException('Return quantity must be greater than zero.');
            }

            $requested[$saleLineId] = isset($requested[$saleLineId])
                ? $requested[$saleLineId]->plus($quantity)
                : $quantity;

            // Bonus units returned alongside this line's paid quantity
            // (audit section 3 "Sales", "bonus/free quantity"): credits
            // nothing (see the money loop below, which never reads this),
            // only restocks - a return is always anchored on a positive paid
            // quantity, a bonus-only return is out of scope for this pass.
            $bonusQuantity = Quantity::of($line['bonus_quantity'] ?? '0');

            if ($bonusQuantity->isNegative()) {
                throw new InvalidArgumentException('Bonus return quantity cannot be negative.');
            }

            $requestedBonus[$saleLineId] = isset($requestedBonus[$saleLineId])
                ? $requestedBonus[$saleLineId]->plus($bonusQuantity)
                : $bonusQuantity;
        }

        ksort($requested);

        // Every line of the sale is locked, not just the returned ones: the
        // components below are split across all of them, so a concurrent
        // return against any line changes what this one may credit.
        $saleLines = SaleLine::where('sale_id', $sale->id)->with('item')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach (array_keys($requested) as $saleLineId) {
            if (! $saleLines->has($saleLineId)) {
                throw new InvalidArgumentException("Line [{$saleLineId}] does not belong to this sale.");
            }
        }

        $components = static::saleComponents($sale, $saleLines);
        $credited = static::alreadyCredited(array_keys($requested), $excludeReturnId);
        $movedStock = static::saleLinesThatMovedStock(array_keys($requested));

        $preparedLines = [];
        $taxable = Money::zero();
        $nontaxable = Money::zero();
        $vat = Money::zero();
        $tds = Money::zero();
        $roundOff = Money::zero();

        foreach ($requested as $saleLineId => $quantity) {
            $saleLine = $saleLines[$saleLineId];

            if (! isset($components[$saleLineId])) {
                throw new InvalidArgumentException("Line [{$saleLineId}] has a negative value and cannot be returned.");
            }

            $lineQuantity = Quantity::of($saleLine->quantity);
            $alreadyReturned = $credited[$saleLineId]['quantity'];
            $remaining = $lineQuantity->minus($alreadyReturned);

            if ($quantity->isGreaterThan($remaining)) {
                throw new InvalidArgumentException(
                    "Cannot return {$quantity->formatQuantity()} of line [{$saleLineId}]; only {$remaining->formatQuantity()} remains returnable."
                );
            }

            $bonusQuantity = $requestedBonus[$saleLineId] ?? Quantity::zero();
            $lineBonusQuantity = Quantity::of($saleLine->bonus_quantity ?? '0');
            $alreadyReturnedBonus = $credited[$saleLineId]['bonus_quantity'];
            $remainingBonus = $lineBonusQuantity->minus($alreadyReturnedBonus);

            if ($bonusQuantity->isGreaterThan($remainingBonus)) {
                throw new InvalidArgumentException(
                    "Cannot return {$bonusQuantity->formatQuantity()} bonus units of line [{$saleLineId}]; only {$remainingBonus->formatQuantity()} remain returnable."
                );
            }

            // The return that takes a line's last remaining quantity gets
            // "the component minus everything already credited for it", so
            // no paisa is ever stranded or invented (C6).
            $isFinalReturn = $quantity->isEqualTo($remaining);

            $share = function (string $component) use ($isFinalReturn, $components, $credited, $saleLineId, $quantity, $lineQuantity): Money {
                $whole = $components[$saleLineId][$component];

                return $isFinalReturn
                    ? $whole->minus($credited[$saleLineId][$component])
                    : $whole->multipliedByFraction($quantity, $lineQuantity);
            };

            $net = $share('net');
            $lineVat = $share('vat');
            $lineTds = $share('tds');
            $lineRoundOff = $share('round_off');

            if ($saleLine->vatable) {
                $taxable = $taxable->plus($net);
            } else {
                $nontaxable = $nontaxable->plus($net);
            }

            $vat = $vat->plus($lineVat);
            $tds = $tds->plus($lineTds);
            $roundOff = $roundOff->plus($lineRoundOff);

            $preparedLines[] = [
                'sale_line' => $saleLine,
                'quantity' => $quantity,
                'bonus_quantity' => $bonusQuantity,
                'net' => $net,
                'vat' => $lineVat,
                'tds' => $lineTds,
                'round_off' => $lineRoundOff,
                'moves_stock' => in_array($saleLineId, $movedStock, true),
            ];
        }

        // The sale's Round Off is already inside its total, so the share of it
        // this return gives back is inside the credit note total too (signed:
        // a negative Round Off shrinks the credit).
        $total = $taxable->plus($nontaxable)->plus($vat)->plus($roundOff);

        if (! $total->isPositive()) {
            throw new InvalidArgumentException('This return has no value left to credit.');
        }

        if ($tds->isGreaterThan($total)) {
            throw new InvalidArgumentException('The TDS being reversed cannot exceed the credit note total.');
        }

        return [
            'lines' => $preparedLines,
            'taxable' => $taxable,
            'nontaxable' => $nontaxable,
            'vat' => $vat,
            'tds' => $tds,
            'roundOff' => $roundOff,
            'total' => $total,
        ];
    }

    /**
     * The returnable components of every line of the original sale,
     * keyed by sale line id:
     *
     * - `net`: the line's value after its own discount AND its share of the
     *   header discount. The header discount is not reconstructed from a
     *   ratio (the old code divided by a subtotal it never stored and lost a
     *   paisa doing it): the amount the header discount removed from each
     *   group is the group's own subtotal minus the stored `taxable_amount`
     *   / `nontaxable_amount`, and `Money::allocate()` splits exactly that
     *   across the group's lines. The nets therefore sum back to
     *   `taxable_amount` and `nontaxable_amount` to the paisa.
     * - `vat`: the invoice's VAT allocated across the vatable lines by net.
     * - `tds`: the invoice's TDS allocated across every line by net (TDS is
     *   withheld on the taxable + exempt base, C3 step 8).
     * - `round_off`: the invoice's signed Round Off allocated across every
     *   line by net, so a return gives back its share of it (it is part of
     *   the invoice total the customer owes).
     *
     * @param  EloquentCollection<int, SaleLine>  $saleLines
     * @return array<int, array{net: Money, vat: Money, tds: Money, round_off: Money}>
     */
    private static function saleComponents(Sale $sale, EloquentCollection $saleLines): array
    {
        $vatableTotals = [];
        $nonVatableTotals = [];

        foreach ($saleLines as $saleLine) {
            $lineTotal = Money::of($saleLine->line_total);

            // A negative line (legacy parity, SAL-03) is not returnable itself.
            // Its value is spread over the returnable lines like the header
            // discount (see netOfHeaderDiscount()), so returning everything
            // credits exactly the stored invoice total and never more than
            // the customer paid.
            if ($lineTotal->isNegative()) {
                continue;
            }

            if ($saleLine->vatable) {
                $vatableTotals[$saleLine->id] = $lineTotal;
            } else {
                $nonVatableTotals[$saleLine->id] = $lineTotal;
            }
        }

        $net = static::netOfHeaderDiscount($vatableTotals, Money::of($sale->taxable_amount))
            + static::netOfHeaderDiscount($nonVatableTotals, Money::of($sale->nontaxable_amount));

        ksort($net);

        $vat = static::shareByLine(
            Money::of($sale->vat_amount),
            array_intersect_key($net, $vatableTotals),
        );

        $tds = static::shareByLine(Money::of($sale->tds_amount), $net);

        // Round Off is spread over the returnable lines by net, like TDS. A
        // sale whose returnable lines are all worth nothing has no weight to
        // spread it by (allocate() refuses all-zero weights), so those lines
        // carry none.
        $roundOff = Money::sum($net)->isZero()
            ? array_map(static fn (): Money => Money::zero(), $net)
            : static::shareByLine(Money::of($sale->round_off ?? '0'), $net);

        $components = [];

        foreach ($net as $saleLineId => $lineNet) {
            $components[$saleLineId] = [
                'net' => $lineNet,
                'vat' => $vat[$saleLineId] ?? Money::zero(),
                'tds' => $tds[$saleLineId] ?? Money::zero(),
                'round_off' => $roundOff[$saleLineId] ?? Money::zero(),
            ];
        }

        return $components;
    }

    /**
     * Each line's value after the header discount: the group's share of the
     * discount is `subtotal - $groupTotalAfterDiscount` (exact, both sides
     * are stored values) and `Money::allocate()` hands it out by line value,
     * so the results sum back to $groupTotalAfterDiscount exactly.
     *
     * @param  array<int, Money>  $lineTotals
     * @return array<int, Money>
     */
    private static function netOfHeaderDiscount(array $lineTotals, Money $groupTotalAfterDiscount): array
    {
        if ($lineTotals === []) {
            return [];
        }

        // Includes any negative lines' value, since $lineTotals holds only the
        // returnable (non-negative) lines but $groupTotalAfterDiscount is the
        // stored group total with the negative lines in it.
        $discount = Money::sum($lineTotals)->minus($groupTotalAfterDiscount);

        if ($discount->isZero()) {
            return $lineTotals;
        }

        $shares = static::shareByLine($discount, $lineTotals);
        $net = [];

        foreach ($lineTotals as $saleLineId => $lineTotal) {
            $net[$saleLineId] = $lineTotal->minus($shares[$saleLineId]);
        }

        return $net;
    }

    /**
     * `Money::allocate()` keyed by sale line id. A zero amount needs no
     * split (and allocate() rightly refuses all-zero weights), so it short
     * circuits to zero shares.
     *
     * @param  array<int, Money>  $weights
     * @return array<int, Money>
     */
    private static function shareByLine(Money $amount, array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        if ($amount->isZero()) {
            return array_map(static fn (): Money => Money::zero(), $weights);
        }

        $ids = array_keys($weights);
        $parts = $amount->allocate(array_values($weights));

        return array_combine($ids, $parts);
    }

    /**
     * Quantity and credited components already claimed against each sale
     * line by a 'pending' or 'posted' return, keyed by sale line id.
     *
     * Summed in PHP as exact decimals rather than with a SQL `SUM()`:
     * SQLite hands a DECIMAL sum back as a float, which is precisely the
     * class of error this whole change exists to remove.
     *
     * @param  array<int, int>  $saleLineIds
     * @return array<int, array{quantity: Quantity, bonus_quantity: Quantity, net: Money, vat: Money, tds: Money, round_off: Money}>
     */
    private static function alreadyCredited(array $saleLineIds, ?int $excludeReturnId = null): array
    {
        $credited = [];

        foreach ($saleLineIds as $saleLineId) {
            $credited[$saleLineId] = [
                'quantity' => Quantity::zero(),
                'bonus_quantity' => Quantity::zero(),
                'net' => Money::zero(),
                'vat' => Money::zero(),
                'tds' => Money::zero(),
                'round_off' => Money::zero(),
            ];
        }

        // The quantity cap and the C6 last-return remainder must count every
        // earlier return of the line, so they are read outside the branch
        // access scope (plan 12, section 5.7; mirrors PurchaseReturn).
        $rows = BranchContext::unrestricted(fn () => SaleReturnLine::query()
            ->whereIn('sale_line_id', $saleLineIds)
            ->whereHas('salesReturn', fn ($query) => $query->whereIn('status', self::ACTIVE_STATUSES))
            ->when($excludeReturnId !== null, fn ($query) => $query->where('sales_return_id', '!=', $excludeReturnId))
            ->get());

        foreach ($rows as $row) {
            $credited[$row->sale_line_id]['quantity'] = $credited[$row->sale_line_id]['quantity']->plus(Quantity::of($row->quantity));
            $credited[$row->sale_line_id]['bonus_quantity'] = $credited[$row->sale_line_id]['bonus_quantity']->plus(Quantity::of($row->bonus_quantity ?? '0'));
            $credited[$row->sale_line_id]['net'] = $credited[$row->sale_line_id]['net']->plus(Money::of($row->net_amount));
            $credited[$row->sale_line_id]['vat'] = $credited[$row->sale_line_id]['vat']->plus(Money::of($row->vat_amount));
            $credited[$row->sale_line_id]['tds'] = $credited[$row->sale_line_id]['tds']->plus(Money::of($row->tds_amount));
            $credited[$row->sale_line_id]['round_off'] = $credited[$row->sale_line_id]['round_off']->plus(Money::of($row->round_off ?? '0'));
        }

        return $credited;
    }

    /**
     * Locks the items this return puts back into stock, ascending id, before
     * the credit note takes the fiscal year: the posting lock order
     * (Item::lockForStockOut()). Left to the stock-movement inserts, InnoDB's
     * foreign-key checks would take these rows only after the fiscal year,
     * against a sale or purchase that holds them and waits on the fiscal year
     * (flags PUR-21). Taken whether or not negative stock is allowed.
     *
     * @param  array<int, int>  $itemIds
     */
    private static function lockReturnedItems(array $itemIds): void
    {
        Item::lockForStockOut($itemIds);
    }

    /**
     * Refuses to cancel a return whose raw material or finished goods have
     * already gone out again: cancelling removes them from the store from the
     * return date on, and a perpetual item can never go below zero whatever
     * `allow_negative_stock` says (M08b). Trading items are not checked, the
     * same as before, and only the perpetual items are locked (ascending id,
     * after the return row and before the reversal takes the fiscal year), so
     * a trading-only return cancels exactly as it always has.
     */
    private static function assertPerpetualStockRemovable(self $salesReturn): void
    {
        $movements = ItemStockMovement::query()
            ->where('reference_type', (new SaleReturnLine)->getMorphClass())
            ->whereIn('reference_id', $salesReturn->lines()->pluck('id'))
            ->where('cancelled', false)
            ->get();

        $perpetualIds = PerpetualStockGuard::perpetualItemIds($movements->pluck('item_id')->all());

        if ($perpetualIds === []) {
            return;
        }

        $items = Item::lockForStockOut($perpetualIds)->keyBy('id');

        PerpetualStockGuard::assertCanRemove($movements, $items, "Cannot cancel {$salesReturn->documentNumber()}");
    }

    /**
     * Which of these sale lines actually moved stock when the sale posted.
     *
     * Stockability is read from the movement the sale wrote, not from the
     * item's current `is_stockable` flag: an item switched to non-stockable
     * after the sale must still return its goods to stock, and one switched
     * ON afterwards must not invent stock that never left.
     *
     * @param  array<int, int>  $saleLineIds
     * @return list<int>
     */
    private static function saleLinesThatMovedStock(array $saleLineIds): array
    {
        return ItemStockMovement::query()
            ->where('reference_type', (new SaleLine)->getMorphClass())
            ->whereIn('reference_id', $saleLineIds)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Goods come back in BASE units: the returned quantity (paid plus any
     * bonus units returned alongside it) times the original line's
     * `unit_conversion_factor` (audit P0-12, and section 3 "Sales" for the
     * bonus addition). Returning 1 Box of an item sold in Boxes of 12 puts
     * 12 base units back.
     *
     * `$costValue` is the perpetual cost linkedReturnCosts() priced the line
     * at, which the credit note has already posted; null for a trading item.
     *
     * @param  array{sale_line: SaleLine, quantity: Quantity, bonus_quantity?: Quantity}  $line
     */
    private static function recordReturnMovement(array $line, SaleReturnLine $returnLine, string $date, int $storeId, ?Money $costValue = null): void
    {
        $saleLine = $line['sale_line'];
        $baseQuantity = static::returnBaseQuantity($line);

        if ($costValue !== null) {
            $saleLine->item->recordStockMovement(
                StockMovementType::SaleReturn,
                $baseQuantity->toString(),
                $date,
                $storeId,
                $returnLine,
                costValue: $costValue,
            );

            return;
        }

        $saleLine->item->recordStockMovement(
            StockMovementType::SaleReturn,
            $baseQuantity->toString(),
            $date,
            $storeId,
            $returnLine,
        );
    }

    /**
     * Revenue debited/credited back per account (audit section 3 "Sales",
     * "service revenue"): reverses each returned line against the SAME
     * account the original sale would have credited (`item->account_id ??
     * INI20`), rather than a single hardcoded Sales Revenue line - matching
     * Purchase::post()'s own per-item grouping and Sale::revenueByAccount()'s
     * mirror of it. Shared by a linked return (postCreditNote(), which maps
     * each line's `sale_line->item` in) and an unlinked one (postUnlinked(),
     * which already has the item), so both group revenue the same way.
     *
     * No header-discount reallocation is needed here (unlike Sale::
     * revenueByAccount()): a linked line's `net` already has its share of
     * the header discount baked in (saleComponents()/netOfHeaderDiscount()),
     * and an unlinked return supports no header discount at all, so summing
     * `net` per account is exact on its own either way.
     *
     * @param  list<array{item: Item, net: Money}>  $entries
     * @return array<int, Money>
     */
    private static function revenueByAccount(array $entries, int $fallbackAccountId): array
    {
        $byAccount = [];

        foreach ($entries as $entry) {
            $accountId = $entry['item']->account_id ?? $fallbackAccountId;
            $byAccount[$accountId] = ($byAccount[$accountId] ?? Money::zero())->plus($entry['net']);
        }

        return array_filter($byAccount, static fn (Money $amount): bool => ! $amount->isZero());
    }

    /**
     * A linked return line's quantity in base units: paid plus bonus, times
     * the original sale line's conversion factor (see recordReturnMovement()).
     *
     * @param  array{sale_line: SaleLine, quantity: Quantity, bonus_quantity?: Quantity}  $line
     */
    private static function returnBaseQuantity(array $line): Quantity
    {
        return $line['quantity']
            ->plus($line['bonus_quantity'] ?? Quantity::zero())
            ->multipliedBy(Quantity::of($line['sale_line']->unit_conversion_factor));
    }

    /**
     * The perpetual cost each linked return line brings back (MC8), keyed
     * like `$lines`. Only lines that moved stock on the way out and whose
     * item is perpetual get an entry; every other line stays exactly as
     * before. Must run after lockReturnedItems().
     *
     * @param  array<int, array{sale_line: SaleLine, quantity: Quantity, bonus_quantity?: Quantity, moves_stock: bool}>  $lines
     * @return array<int, Money>
     */
    private static function linkedReturnCosts(array $lines, string $date): array
    {
        $costs = [];

        foreach ($lines as $key => $line) {
            if (! $line['moves_stock'] || ! $line['sale_line']->item->isPerpetual()) {
                continue;
            }

            $costs[$key] = static::linkedReturnCost($line['sale_line'], static::returnBaseQuantity($line), $date);
        }

        return $costs;
    }

    /**
     * The original sale movement's cost share for `$baseQuantity` coming
     * back (MC8), anchored cumulatively exactly like the commission clawback
     * (commissionReversalLines()) so rounding never drifts: after this
     * return, the cost returned across every live return of the sale line
     * must be `sale cost x returned qty / sold qty` (one HalfUp rounding), so
     * this return takes that target minus what the live returns already took.
     * The return that brings the line back in full takes exactly the
     * remainder, so a fully returned line puts back its sale cost to the
     * paisa and the GL (EXE10 nets to zero for it) matches the subledger.
     * A cancelled return drops out of both sums. Floored at zero: a return
     * never relieves inventory.
     *
     * "Already returned" is read from the live SaleReturn movements' own
     * `cost_value`, the same figure the earlier credit notes posted.
     *
     * A sale movement without a `cost_value` cannot exist for a perpetual
     * item (MC1 freezes the class once an item has any movement); if one is
     * ever found the line falls back to issueCost(), like an unlinked return.
     */
    private static function linkedReturnCost(SaleLine $saleLine, Quantity $baseQuantity, string $date): Money
    {
        if (! $baseQuantity->isPositive()) {
            return Money::zero();
        }

        $saleMovement = ItemStockMovement::query()
            ->where('reference_type', $saleLine->getMorphClass())
            ->where('reference_id', $saleLine->getKey())
            ->where('movement_type', StockMovementType::Sale->value)
            ->where('cancelled', false)
            ->first();

        if ($saleMovement === null || $saleMovement->cost_value === null) {
            return PerpetualCosting::issueCost($saleLine->item, $baseQuantity, $date);
        }

        $soldQuantity = Quantity::of($saleMovement->quantity);
        $soldCost = Money::of($saleMovement->cost_value);

        $earlierReturns = ItemStockMovement::query()
            ->where('reference_type', (new SaleReturnLine)->getMorphClass())
            ->whereIn('reference_id', SaleReturnLine::query()->where('sale_line_id', $saleLine->getKey())->select('id'))
            ->where('cancelled', false)
            ->get(['quantity', 'cost_value']);

        $returnedQuantity = Quantity::sum($earlierReturns->map(fn (ItemStockMovement $movement): Quantity => Quantity::of($movement->quantity)));
        $returnedCost = Money::sum($earlierReturns->map(fn (ItemStockMovement $movement): Money => Money::of($movement->cost_value ?? '0')));

        $returnedAfter = $returnedQuantity->plus($baseQuantity);

        $target = ! $soldQuantity->isPositive() || $returnedAfter->isGreaterThanOrEqualTo($soldQuantity)
            ? $soldCost
            : $soldCost->multipliedByFraction($returnedAfter, $soldQuantity);

        return Money::max(Money::zero(), $target->minus($returnedCost));
    }

    /**
     * The perpetual cost each unlinked return line brings back (MC8), keyed
     * by line index: PerpetualCosting::issueCost() as of the return date,
     * there being no sale movement to take a share of. Costed per item and
     * split back across that item's lines by quantity, as Sale does, so two
     * lines of one item are priced off the same balance consistently. A
     * negative quantity on a perpetual line is refused: it would take goods
     * OUT of stock through a credit note. Must run after lockReturnedItems().
     *
     * @param  array<int, array{item: Item, item_unit_id: int|null, bonus_quantity: Quantity}>  $preparedLines
     * @param  array<int, LineTotals>  $lineTotals
     * @return array<int, Money>
     */
    private static function unlinkedReturnCosts(array $preparedLines, array $lineTotals, string $date): array
    {
        /** @var array<int, array{item: Item, quantity: Quantity, lines: array<int, Quantity>}> $byItem */
        $byItem = [];

        foreach ($preparedLines as $index => $prepared) {
            $item = $prepared['item'];

            if (! $item->is_stockable || ! $item->isPerpetual()) {
                continue;
            }

            $line = $lineTotals[$index];
            $baseQuantity = $line->baseQuantity->plus($prepared['bonus_quantity']->multipliedBy($line->conversionFactor));

            if ($baseQuantity->isNegative()) {
                throw new InvalidArgumentException("{$item->name} cannot be returned with a negative quantity.");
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

        return $costs;
    }

    /**
     * The inventory half of a credit note (MC8): one debit per class account
     * (AS12 Raw Material, AS14 Finished Goods) and one Cr Cost of Goods Sold
     * (EXE10) for the total, the exact mirror of Sale's COGS pair. Empty when
     * no perpetual line is being returned, so a trading return's voucher is
     * unchanged and EXE10 is never looked up.
     *
     * @param  array<int, array<string, mixed>>  $lines  Linked (`sale_line`) or unlinked (`item`) lines.
     * @param  array<int, Money>  $costs  Keyed like `$lines`.
     * @return list<array{account_id: int, debit: string, credit: string, narration: string}>
     */
    private static function inventoryReturnLines(array $lines, array $costs): array
    {
        $byAccount = [];

        foreach ($costs as $key => $cost) {
            /** @var Item $item */
            $item = $lines[$key]['item'] ?? $lines[$key]['sale_line']->item;
            $accountId = $item->inventoryAccountId();
            $byAccount[$accountId] = ($byAccount[$accountId] ?? Money::zero())->plus($cost);
        }

        $byAccount = array_filter($byAccount, static fn (Money $amount): bool => $amount->isPositive());

        if ($byAccount === []) {
            return [];
        }

        $voucherLines = [];

        foreach ($byAccount as $accountId => $amount) {
            $voucherLines[] = ['account_id' => $accountId, 'debit' => $amount->toString(), 'credit' => '0', 'narration' => 'Cost of goods returned'];
        }

        $voucherLines[] = [
            'account_id' => ManufacturingAccounts::id(ManufacturingAccounts::COGS),
            'debit' => '0',
            'credit' => Money::sum($byAccount)->toString(),
            'narration' => 'Cost of goods returned',
        ];

        return $voucherLines;
    }

    /**
     * @param  array{taxable: Money, nontaxable: Money, vat: Money, tds: Money, roundOff: Money, total: Money, lines: list<array{sale_line: SaleLine, net: Money}>}  $prepared
     * @param  int  $branchId  The return's own branch (its sale's), which the whole voucher posts into.
     * @param  list<array{account_id: int, debit: string, credit: string, narration: string}>  $inventoryLines  See inventoryReturnLines().
     * @param  int|null  $projectId  The return's project, stamped on every line of the voucher.
     * @param  bool  $allowInactiveProject  True when approving an already-requested return: it was validated against an open project when raised, so a project completed since must not strand it.
     */
    private static function postCreditNote(Sale $sale, array $prepared, string $date, ?string $reason, User $actor, int $branchId, array $inventoryLines = [], ?int $projectId = null, bool $allowInactiveProject = false): JournalVoucher
    {
        $sale->loadMissing('customer');

        $voucherLines = [];

        $salesAccountId = Account::where('code', 'INI20')->firstOrFail()->id;

        $revenueEntries = array_map(
            static fn (array $line): array => ['item' => $line['sale_line']->item, 'net' => $line['net']],
            $prepared['lines'],
        );

        foreach (static::revenueByAccount($revenueEntries, $salesAccountId) as $accountId => $amount) {
            $voucherLines[] = ['account_id' => $accountId, 'debit' => $amount->toString(), 'credit' => '0', 'narration' => 'Sales return'];
        }

        if ($prepared['vat']->isPositive()) {
            $vatPayableId = Account::where('code', 'LIA20')->firstOrFail()->id;
            $voucherLines[] = [
                'account_id' => $vatPayableId,
                'debit' => $prepared['vat']->toString(),
                'credit' => '0',
                'narration' => 'VAT reversed',
            ];
        }

        // The sale credited INI31 for a positive Round Off, so giving its share
        // back debits INI31 (and credits it for a negative one). Together with
        // net + VAT it makes the debit side equal the return total the
        // customer leg below credits.
        $roundOffLine = RoundOffPosting::line($prepared['roundOff'], creditWhenPositive: false);

        if ($roundOffLine !== null) {
            $voucherLines[] = $roundOffLine;
        }

        $customerCredit = $prepared['total']->minus($prepared['tds']);

        // A zero line is not a posting (C4); it only happens when the whole
        // credit was withheld as TDS, in which case the customer's ledger
        // genuinely does not move.
        if ($customerCredit->isPositive()) {
            $voucherLines[] = [
                'account_id' => $sale->customer->account_id,
                'debit' => '0',
                'credit' => $customerCredit->toString(),
                'narration' => 'Sales return credit note',
            ];
        }

        if ($prepared['tds']->isPositive()) {
            $voucherLines[] = [
                'account_id' => $sale->tds_account_id,
                'debit' => '0',
                'credit' => $prepared['tds']->toString(),
                'narration' => 'TDS reversed',
            ];
        }

        // Same voucher as the credit note, so the clawback posts atomically
        // with the return and cancel() reverses it along with everything
        // else (JournalVoucher::reverse() mirrors every line).
        array_push($voucherLines, ...static::commissionReversalLines($sale, $prepared['total']));

        // The perpetual cost coming back into inventory (MC8), last so the
        // money-side lines keep their order. Empty for trading items.
        array_push($voucherLines, ...$inventoryLines);

        return JournalVoucher::post(
            [
                'voucher_type' => VoucherType::SaleReturn->value,
                'date' => $date,
                'narration' => static::voucherNarration("Return against sale #{$sale->id}".($reason ? ": {$reason}" : '')),
                'branch_id' => $branchId,
                'project_id' => $projectId,
                'allow_inactive_project' => $allowInactiveProject || JournalVoucher::isSameProject($projectId, $sale->project_id),
            ],
            $voucherLines,
            $actor,
            // Every line of the credit-note voucher carries the same compact
            // narration (audit section 3 "Sales", "ledger narrations"). A
            // credit note has no settlement leg of its own, so it always reads
            // "{number} - Credit" (SettlementNarration::forMode(null)).
            lineNarration: fn (JournalVoucher $voucher): string => SettlementNarration::line(static::creditNoteNumberFor($voucher), null),
        );
    }

    /**
     * The agent's commission on the returned goods, clawed back (SAL-07):
     * debit the agent's payable, credit Sales Commission (EXE22) - the exact
     * mirror of the pair Sale::voucherLines() posted.
     *
     * Pro-rated by value, anchored cumulatively so rounding never drifts:
     * after this return, the commission reversed across every posted return
     * of the sale must be `commission x returned / sale total` (one HalfUp
     * rounding), so this return reverses that target minus what the other
     * posted returns already reversed. The return that brings the returned
     * value up to the sale total takes exactly the remainder (C6's
     * last-quantity rule, applied to the commission), so a sale returned in
     * full reverses its commission to the paisa, and the running total can
     * never exceed the commission. A cancelled return drops out of both sums,
     * so the next return re-anchors on what is still live. The target is
     * floored at zero: the reversal is never a fresh commission charge.
     *
     * "Already reversed" is read from the EXE22 credits on the posted
     * returns' own vouchers rather than a stored column: the ledger is the
     * single source of truth, a cancelled return's share disappears with its
     * status, and returns posted before this rule simply count as zero (the
     * next return catches their share up).
     *
     * Callers hold the sale row lock (record(), approve()), so two returns of
     * the same sale cannot both read the same "already reversed".
     *
     * @return list<array{account_id: int, debit: string, credit: string, narration: string}>
     */
    private static function commissionReversalLines(Sale $sale, Money $returnTotal): array
    {
        $commission = Money::of($sale->commission_amount ?? '0');

        if (! $commission->isPositive()) {
            return [];
        }

        $agentAccountId = static::commissionPayableAccountId($sale);

        // A commission saved without an agent (before flags G-15) was never
        // posted by Sale::voucherLines(), so there is nothing to claw back.
        if ($agentAccountId === null) {
            return [];
        }

        $commissionExpenseId = Account::where('code', 'EXE22')->firstOrFail()->id;

        // The commission remainder (SAL-07) counts every earlier return and
        // its voucher lines, so both are read outside the branch access scope.
        $postedReturns = BranchContext::unrestricted(fn () => static::query()
            ->where('sale_id', $sale->id)
            ->where('status', 'posted')
            ->get(['id', 'total', 'journal_voucher_id']));

        $returnedValue = Money::sum($postedReturns->map(fn (self $salesReturn): Money => Money::of($salesReturn->total)))
            ->plus($returnTotal);

        $alreadyReversed = Money::sum(
            BranchContext::unrestricted(fn () => JournalVoucherLine::query()
                ->whereIn('journal_voucher_id', $postedReturns->pluck('journal_voucher_id')->filter()->all())
                ->where('account_id', $commissionExpenseId)
                ->get(['credit']))
                ->map(fn (JournalVoucherLine $line): Money => Money::of($line->credit))
        );

        // A sale total is always positive (C3 step 7), but a non-positive
        // one cannot be divided by: any return then counts as completing it.
        $saleTotal = Money::of($sale->total);
        $target = $returnedValue->isGreaterThanOrEqualTo($saleTotal)
            ? $commission
            : $commission->multipliedByFraction($returnedValue, $saleTotal);

        $reversal = Money::max(Money::zero(), $target->minus($alreadyReversed));

        if ($reversal->isZero()) {
            return [];
        }

        return [
            ['account_id' => $agentAccountId, 'debit' => $reversal->toString(), 'credit' => '0', 'narration' => 'Commission reversed'],
            ['account_id' => $commissionExpenseId, 'debit' => '0', 'credit' => $reversal->toString(), 'narration' => 'Commission reversed'],
        ];
    }

    /**
     * The ledger account the sale credited its commission to. Normally the
     * agent's own account; an agent row can be deleted after the sale
     * (`sales.agent_id` is nullOnDelete) while its ledger account, which has
     * postings, stays - so it is then read off the sale's own voucher. An
     * inactive agent is still the party owed (or owing) the commission and
     * is used as is. Null means the sale never posted a commission.
     */
    private static function commissionPayableAccountId(Sale $sale): ?int
    {
        $sale->loadMissing('agent:id,account_id');

        if ($sale->agent?->account_id) {
            return (int) $sale->agent->account_id;
        }

        if (! $sale->journal_voucher_id) {
            return null;
        }

        // Unrestricted: the sale's voucher is read whole whoever asks.
        $accountId = BranchContext::unrestricted(fn (): mixed => JournalVoucherLine::query()
            ->where('journal_voucher_id', $sale->journal_voucher_id)
            ->where('credit', '>', 0)
            ->whereHas('account.subgroup', fn (Builder $query) => $query->where('name', 'Sales Agents'))
            ->value('account_id'));

        return $accountId === null ? null : (int) $accountId;
    }

    /**
     * The optional immediate cash/bank refund: the customer's credit note
     * balance is paid straight back out, so their ledger nets to where it
     * stood before the sale.
     *
     * Split cash+bank refund (audit section 4 polish, "split cash+bank
     * refund"), for both a linked and an unlinked return: `refund_cash_
     * amount`/`refund_bank_amount` must add up to $customerCredit exactly
     * (DocumentCalculator::assertExactSplit(), C3) when either is set. A
     * return posted before this feature existed (or one that only ever set
     * `refund_account_id`, matching the form's original single-account
     * picker) still refunds the whole credit through that one account -
     * additive, not a breaking change.
     *
     * `$customerAccountId` is passed in rather than derived from `$sale`
     * here, because an unlinked return (postUnlinked()) has no Sale to read
     * a customer off at all (C7 "returns without a bill").
     */
    private static function postRefund(self $salesReturn, int $customerAccountId, Money $customerCredit, string $date, User $actor, bool $allowInactiveProject = false): void
    {
        if (! $customerCredit->isPositive()) {
            return;
        }

        $hasSplit = $salesReturn->refund_cash_amount !== null || $salesReturn->refund_bank_amount !== null;

        if ($hasSplit) {
            $cash = Money::of($salesReturn->refund_cash_amount ?? '0');
            $bank = Money::of($salesReturn->refund_bank_amount ?? '0');

            DocumentCalculator::assertExactSplit($customerCredit, $cash, $bank);

            if ($bank->isPositive() && ! $salesReturn->refund_account_id) {
                throw new InvalidArgumentException('A bank account is required for the bank portion of a refund.');
            }
        } elseif ($salesReturn->refund_account_id) {
            $cash = Money::zero();
            $bank = $customerCredit;
        } else {
            return;
        }

        // Money leaves the business, so every money account is CREDITED and
        // the customer is DEBITED: the credit note already credited them,
        // and the refund clears that credit balance back to where it stood
        // before the sale. Reversing these two legs would both double the
        // customer's credit and inflate cash/bank.
        $voucherLines = [];

        if ($cash->isPositive()) {
            $voucherLines[] = [
                'account_id' => Account::where('code', 'AS1')->firstOrFail()->id,
                'debit' => '0',
                'credit' => $cash->toString(),
                'narration' => 'Refund settlement',
            ];
        }

        if ($bank->isPositive()) {
            $voucherLines[] = ['account_id' => $salesReturn->refund_account_id, 'debit' => '0', 'credit' => $bank->toString(), 'narration' => 'Refund settlement'];
        }

        if ($voucherLines === []) {
            return;
        }

        $voucherLines[] = ['account_id' => $customerAccountId, 'debit' => $cash->plus($bank)->toString(), 'credit' => '0', 'narration' => 'Refund settlement'];

        $mode = $cash->isPositive() && $bank->isPositive() ? 'partial' : ($cash->isPositive() ? 'cash' : 'bank');

        $refundVoucher = JournalVoucher::post(
            [
                'voucher_type' => VoucherType::Journal->value,
                'date' => $date,
                'narration' => "Refund for {$salesReturn->documentNumber()}",
                // The refund is paid out where the return was taken, and it
                // settles that branch's credit note, so both legs sit in the
                // return's branch (plan 12, section 5.3 party-line rule).
                'branch_id' => $salesReturn->branch_id,
                'project_id' => static::projectIdOrNull($salesReturn->project_id),
                'allow_inactive_project' => $allowInactiveProject || JournalVoucher::isSameProject($salesReturn->project_id, $salesReturn->sale?->project_id),
            ],
            $voucherLines,
            $actor,
            lineNarration: fn (): string => SettlementNarration::line($salesReturn->documentNumber(), $mode),
        );

        $salesReturn->update(['refund_journal_voucher_id' => $refundVoucher->id]);
    }

    /**
     * Re-checks, at approval time, that every line of this already-persisted
     * request still fits inside what its sale line has left - counting every
     * OTHER active return but not this one.
     *
     * @param  EloquentCollection<int, SaleReturnLine>  $storedLines
     */
    private function assertQuantitiesStillAvailable(Sale $sale, EloquentCollection $storedLines): void
    {
        $saleLines = SaleLine::where('sale_id', $sale->id)
            ->whereIn('id', $storedLines->pluck('sale_line_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $credited = static::alreadyCredited($storedLines->pluck('sale_line_id')->all(), $this->getKey());

        foreach ($storedLines as $line) {
            $saleLine = $saleLines->get($line->sale_line_id);

            if (! $saleLine) {
                throw new InvalidArgumentException("Line [{$line->sale_line_id}] no longer belongs to this sale.");
            }

            $remaining = Quantity::of($saleLine->quantity)->minus($credited[$line->sale_line_id]['quantity']);

            if (Quantity::of($line->quantity)->isGreaterThan($remaining)) {
                throw new InvalidArgumentException(
                    "This request can no longer be approved: only {$remaining->formatQuantity()} of line [{$line->sale_line_id}] remains returnable."
                );
            }

            $remainingBonus = Quantity::of($saleLine->bonus_quantity ?? '0')->minus($credited[$line->sale_line_id]['bonus_quantity']);

            if (Quantity::of($line->bonus_quantity ?? '0')->isGreaterThan($remainingBonus)) {
                throw new InvalidArgumentException(
                    "This request can no longer be approved: only {$remainingBonus->formatQuantity()} bonus units of line [{$line->sale_line_id}] remain returnable."
                );
            }
        }
    }

    /**
     * A return is dated on or after the sale it credits, and inside a fiscal
     * year that is open (or deliberately reopened for correction, which the
     * guard gates on admin + reason). A credit note dated before its own
     * invoice is not a thing the VAT book can represent.
     *
     * The date is normalised to zero-padded Y-m-d first (normalisedDate()),
     * so the string comparison against the sale date is a true date
     * comparison even for an input like "2026-6-5".
     */
    private static function validatedDate(string $date, Sale $sale, User $actor): string
    {
        $date = static::normalisedDate($date);
        $saleDate = $sale->date->format('Y-m-d');

        if ($date < $saleDate) {
            throw new InvalidArgumentException("A return cannot be dated before its sale ({$saleDate}).");
        }

        ClosedFiscalYearGuard::assertDateInOpenYear($date, $actor);

        return $date;
    }

    /**
     * Money can only be refunded out of a cash or bank account: anything
     * under Current Assets except the party (Sundry Debtors) and Stock
     * subgroups, which are the two Current Asset subgroups this app's chart
     * of accounts uses for things that are not money. Refunding out of a
     * customer or income account was accepted before and silently corrupted
     * both balances.
     */
    private static function validatedRefundAccountId(mixed $refundAccountId): ?int
    {
        if ($refundAccountId === null || $refundAccountId === '') {
            return null;
        }

        $refundAccountId = (int) $refundAccountId;

        if (! static::refundAccountQuery()->whereKey($refundAccountId)->exists()) {
            throw new InvalidArgumentException('A refund can only be paid out of a cash or bank account.');
        }

        return $refundAccountId;
    }

    /**
     * A blank cash/bank refund split field reads as "not given" (postRefund()
     * falls back to the pre-split single-account shape), never a silent
     * zero - the same convention `validatedRefundAccountId()` above uses.
     */
    private static function validatedRefundSplitAmount(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        $money = Money::of($amount);

        if ($money->isNegative()) {
            throw new InvalidArgumentException('A refund amount cannot be negative.');
        }

        return $money->toString();
    }

    /**
     * Which IRD credit note this is: 'correction' (followed by a replacement
     * bill) or 'cancellation', or null for an ordinary return. Stored for
     * reporting only; approve() and posting never depend on it.
     */
    private static function validatedCreditNoteKind(mixed $kind): ?string
    {
        if ($kind === null || $kind === '') {
            return null;
        }

        if (! in_array($kind, ['correction', 'cancellation'], true)) {
            throw new InvalidArgumentException('The credit note kind must be correction or cancellation.');
        }

        return $kind;
    }

    /**
     * The refund settlement for `refund_full_credit`: the customer's whole
     * net credit ($customerCredit = credit note total minus its TDS share) is
     * paid back through the sale's own payment split, so a cash bill refunds
     * cash, a bank bill refunds its bank account and a partial bill refunds
     * out of whatever cash and bank it collected that earlier returns have
     * not already paid back (see partialRefundSplit()). Returns null (keep
     * the explicit refund_* keys) for a credit sale or when there is no
     * credit to refund.
     *
     * Both parts are non-negative and add up to the credit to the paisa,
     * which postRefund()'s assertExactSplit() re-checks. The refund account
     * still goes through validatedRefundAccountId().
     *
     * @return array{0: int|null, 1: string|null, 2: string|null}|null [refund_account_id, refund_cash_amount, refund_bank_amount]
     */
    private static function fullCreditRefund(Sale $sale, Money $customerCredit): ?array
    {
        if ($sale->payment_mode === 'credit' || ! $customerCredit->isPositive()) {
            return null;
        }

        [$cash, $bank] = match ($sale->payment_mode) {
            'cash' => [$customerCredit, null],
            'bank' => [null, $customerCredit],
            'partial' => static::partialRefundSplit($sale, $customerCredit),
            default => throw new InvalidArgumentException("Cannot refund a sale with an unknown payment mode [{$sale->payment_mode}]."),
        };

        if ($bank !== null && $bank->isPositive() && ! $sale->bank_account_id) {
            throw new InvalidArgumentException('The original sale has no bank account to refund the bank portion to.');
        }

        return [
            $sale->payment_mode === 'cash' ? null : static::validatedRefundAccountId($sale->bank_account_id),
            $cash?->toString(),
            $bank?->toString(),
        ];
    }

    /**
     * [cash, bank] parts of $customerCredit for a partial sale (see
     * fullCreditRefund()), sized from what the sale collected and has not
     * yet paid back:
     *
     * - unrefunded cash = sale cash_amount minus the cash refunded by the
     *   sale's posted returns that carry a refund voucher, floored at zero;
     * - unrefunded bank likewise, where a return refunded through the single
     *   `refund_account_id` path (no split columns) counts its whole net
     *   credit (total minus TDS) as bank, exactly as postRefund() paid it.
     *
     * When those cover the credit, cash = min(credit, unrefunded cash) and
     * bank = credit - cash, which is <= unrefunded bank. Otherwise (legacy
     * or hand-adjusted figures) it falls back to the sale's original
     * proportion: bank = credit x sale bank / (sale cash + sale bank) with
     * one HalfUp rounding, cash = credit - bank. Either way both parts are
     * non-negative and sum to the credit exactly.
     *
     * Callers hold the sale row lock (record()), which every return posting
     * and approval of this sale also takes, so no new refund can land
     * underneath; and refund_full_credit only comes from the IRD flow on an
     * issued invoice, whose returns cancel() refuses in IRD mode. Returns are
     * read outside the branch access scope: a
     * refund paid out in a branch the user cannot see still counts.
     *
     * @return array{0: Money, 1: Money}
     */
    private static function partialRefundSplit(Sale $sale, Money $customerCredit): array
    {
        $saleCash = Money::of($sale->cash_amount ?? '0');
        $saleBank = Money::of($sale->bank_amount ?? '0');
        $saleSettled = $saleCash->plus($saleBank);

        if (! $saleSettled->isPositive()) {
            throw new InvalidArgumentException('The original sale has no cash or bank settlement to refund through.');
        }

        $refundedReturns = BranchContext::unrestricted(fn () => static::query()
            ->where('sale_id', $sale->getKey())
            ->where('status', 'posted')
            ->whereNotNull('refund_journal_voucher_id')
            ->get(['refund_cash_amount', 'refund_bank_amount', 'total', 'tds_amount']));

        $refundedCash = Money::zero();
        $refundedBank = Money::zero();

        foreach ($refundedReturns as $refunded) {
            if ($refunded->refund_cash_amount !== null || $refunded->refund_bank_amount !== null) {
                $refundedCash = $refundedCash->plus(Money::of($refunded->refund_cash_amount ?? '0'));
                $refundedBank = $refundedBank->plus(Money::of($refunded->refund_bank_amount ?? '0'));
            } else {
                $refundedBank = $refundedBank->plus(Money::of($refunded->total ?? '0')->minus(Money::of($refunded->tds_amount ?? '0')));
            }
        }

        $unrefundedCash = Money::max($saleCash->minus($refundedCash), Money::zero());
        $unrefundedBank = Money::max($saleBank->minus($refundedBank), Money::zero());

        if ($unrefundedCash->plus($unrefundedBank)->isGreaterThanOrEqualTo($customerCredit)) {
            $cash = Money::min($customerCredit, $unrefundedCash);

            return [$cash, $customerCredit->minus($cash)];
        }

        $bank = $customerCredit->multipliedByFraction($saleBank, $saleSettled);

        return [$customerCredit->minus($bank), $bank];
    }

    /**
     * A project id from a request field or a stored column, or null for "no
     * project" (null or blank).
     */
    private static function projectIdOrNull(mixed $projectId): ?int
    {
        if ($projectId === null || $projectId === '') {
            return null;
        }

        return (int) $projectId;
    }

    /**
     * The cash/bank accounts a refund may be paid out of - shared by the
     * server-side check above and the picker the return form renders, so the
     * two can never disagree.
     *
     * @return Builder<Account>
     */
    public static function refundAccountQuery(): Builder
    {
        return Account::query()
            ->where(function (Builder $query) {
                // An account is filed EITHER directly under a group (a bank
                // account the tenant adds under Current Assets) or under a
                // subgroup (seeded Cash In Hand lives under Cash-In-Hand),
                // so both routes to "Current Assets" have to be checked.
                $query->whereHas('group', fn (Builder $group) => $group->where('name', 'Current Assets'))
                    ->orWhereHas('subgroup.accountGroup', fn (Builder $group) => $group->where('name', 'Current Assets'));
            })
            ->whereDoesntHave('subgroup', fn (Builder $subgroup) => $subgroup->whereIn('name', self::NON_MONEY_SUBGROUPS))
            // Inter-Branch Clearing sits under Current Assets but is not
            // money: only the system posts it (BranchAccounts, invariant I3).
            ->where(fn (Builder $query) => $query->whereNull('code')->orWhereNotIn('code', BranchAccounts::CONTROL_CODES));
    }

    /**
     * A journal voucher narration cut to the 255 characters
     * journal_vouchers.narration holds (MySQL refuses longer with SQLSTATE
     * 22001), like Sale's and Purchase's edited-document narrations.
     */
    private static function voucherNarration(string $narration): string
    {
        return mb_substr($narration, 0, 255);
    }

    /**
     * Every state transition in this app takes a real reason, capped at the
     * 500 characters C5 fixes so the column and the form agree.
     */
    private static function validatedReason(string $reason, string $action): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException("A reason is required to {$action}.");
        }

        if (mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('The reason may not be longer than 500 characters.');
        }

        return $reason;
    }
}
