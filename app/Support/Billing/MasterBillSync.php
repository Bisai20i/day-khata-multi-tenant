<?php

namespace App\Support\Billing;

use App\Models\CbmsInvoiceLog;
use App\Models\Customer;
use App\Models\MasterBill;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalesReturn;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Keeps the stored Schedule 5 table (`master_bills`, IRD rule 6(ङ), tasks
 * T-N2/T-N3) in step with the documents it lists.
 *
 * Every method is an idempotent upsert keyed on `sale_id` or
 * `sales_return_id`: re-running a sync rebuilds the same row from the
 * document, its lines, its print log and its CBMS log. Only ISSUED documents
 * get a row - a sale with an invoice number, a credit note with a credit-note
 * number that was posted (a cancelled one was posted first). Drafts and
 * pending or rejected return requests never appear.
 *
 * Nothing here catches exceptions. A sync runs inside the posting
 * transaction (through MasterBillObserver), so a failure rolls the posting
 * back rather than leaving Schedule 5 incomplete.
 *
 * Rows are always looked up withoutGlobalScopes() and carry the document's
 * own branch_id, so a branch-restricted user's access scope can neither hide
 * an existing row (and cause a duplicate insert) nor file it in the wrong
 * branch. Documents named by another document (the bill a credit note or a
 * replacement points at) are read outside the branch scope for the same
 * reason.
 *
 * The coordinator's open decisions live in one place each:
 * saleDiscount() (decision 1), creditNoteAttributes() (decision 2),
 * saleActivity() (decision 3) and SENT_IS_REALTIME.
 */
final class MasterBillSync
{
    /**
     * Return statuses that mean the credit note was issued. 'cancelled' is
     * only reachable from 'posted', so a cancelled note was issued and stays
     * listed as inactive; 'pending' and 'rejected' were never numbered.
     *
     * @var list<string>
     */
    private const ISSUED_RETURN_STATUSES = ['posted', 'cancelled'];

    /**
     * The CBMS payload always sends `isrealtime = true` (ird.md 16.3), so a
     * bill the CBMS accepted is recorded as realtime. Change here if a later
     * batch/retry path must report false.
     */
    private const SENT_IS_REALTIME = true;

    /**
     * Rebuilds the Schedule 5 row of an issued sales invoice. Also refreshes
     * the bill this one replaces (its activity flag depends on this row), but
     * only one level deep.
     */
    public function syncSale(Sale $sale, bool $refreshRelated = true): ?MasterBill
    {
        if (! $this->isIssuedSale($sale)) {
            return null;
        }

        $date = $this->dateString($sale->getAttribute('date'));
        $taxable = Money::of($sale->taxable_amount ?? '0');
        $export = Money::of($sale->exportAmount());
        $nonTaxable = Money::of($sale->nontaxable_amount ?? '0')->minus($export);
        $discount = $this->saleDiscount($sale);
        [$isActive, $inactiveReason, $inactiveAt, $inactiveNote] = $this->saleActivity($sale);

        $customerName = $sale->buyer_name;
        $customerPan = $sale->buyer_pan;

        if ($customerName === null && $sale->customer_id !== null) {
            $customer = Customer::query()->find($sale->customer_id, ['id', 'name', 'tpin']);
            $customerName = $customer?->name;
            $customerPan ??= $customer?->tpin;
        }

        $bill = $this->upsert('sale_id', (int) $sale->getKey(), [
            'document_type' => MasterBill::DOCUMENT_INVOICE,
            'branch_id' => $sale->branch_id,
            'fiscal_year_id' => $sale->fiscal_year_id,
            ...$this->dateAttributes($date),
            'bill_no' => $sale->invoice_number,
            'ref_bill_no' => null,
            'customer_name' => $customerName,
            'customer_pan' => $customerPan,
            'amount' => $taxable->plus($nonTaxable)->plus($export)->plus($discount)->toString(),
            'discount' => $discount->toString(),
            'taxable_amount' => $taxable->toString(),
            'non_taxable_amount' => $nonTaxable->toString(),
            'export_amount' => $export->toString(),
            'tax_amount' => Money::of($sale->vat_amount ?? '0')->toString(),
            'total_amount' => Money::of($sale->total ?? '0')->toString(),
            'vat_refund_amount' => Money::zero()->toString(),
            'payment_method' => $sale->payment_mode,
            'transaction_id' => null,
            ...$this->enteredAttributes($sale),
            ...$this->printAttributes($sale),
            ...$this->cbmsAttributes('sale_id', (int) $sale->getKey()),
            'is_bill_active' => $isActive,
            'inactive_reason' => $inactiveReason,
            'cancelled_at' => $inactiveAt,
            'cancel_reason' => $inactiveNote,
        ]);

        if ($refreshRelated && $sale->replaces_sale_id !== null) {
            $this->resyncSale((int) $sale->replaces_sale_id);
        }

        return $bill;
    }

    /**
     * Rebuilds the Schedule 5 row of an issued credit note. A correction or
     * cancellation credit note also refreshes the original bill, whose
     * activity flag it decides.
     */
    public function syncReturn(SalesReturn $return, bool $refreshRelated = true): ?MasterBill
    {
        if (! $this->isIssuedReturn($return)) {
            return null;
        }

        $sale = $return->sale_id !== null
            ? Sale::withoutGlobalScopes()->find($return->sale_id)
            : null;

        $bill = $this->upsert('sales_return_id', (int) $return->getKey(), [
            'document_type' => MasterBill::DOCUMENT_CREDIT_NOTE,
            'branch_id' => $return->branch_id,
            'fiscal_year_id' => $return->fiscal_year_id,
            ...$this->dateAttributes($this->dateString($return->getAttribute('date'))),
            'bill_no' => $return->credit_note_number,
            'ref_bill_no' => $sale?->invoice_number,
            ...$this->creditNoteCustomer($return, $sale),
            ...$this->creditNoteAttributes($return, $sale),
            'vat_refund_amount' => Money::zero()->toString(),
            'payment_method' => $this->refundPaymentMethod($return),
            'transaction_id' => null,
            ...$this->enteredAttributes($return),
            ...$this->printAttributes($return),
            ...$this->cbmsAttributes('sales_return_id', (int) $return->getKey()),
            'is_bill_active' => $return->status !== 'cancelled',
            'inactive_reason' => $return->status === 'cancelled' ? MasterBill::INACTIVE_CANCELLED : null,
            'cancelled_at' => $return->status === 'cancelled' ? $return->cancelled_at : null,
            'cancel_reason' => $return->status === 'cancelled' ? $return->cancel_reason : null,
        ]);

        if ($refreshRelated && $sale !== null && $return->credit_note_kind !== null) {
            $this->syncSale($sale, false);
        }

        return $bill;
    }

    /**
     * Re-reads the print log of a sale or credit note into its row. Creates
     * the row through a full sync when it does not exist yet.
     */
    public function refreshPrint(Model $printable): ?MasterBill
    {
        $key = $this->documentKey($printable);

        if ($key === null) {
            return null;
        }

        $bill = MasterBill::withoutGlobalScopes()->where($key, $printable->getKey())->first();

        if ($bill === null) {
            return $this->syncDocument($printable);
        }

        $bill->fill($this->printAttributes($printable))->save();

        return $bill;
    }

    /**
     * Writes the CBMS sync state of a document into its row. Only a log with
     * status 'sent' marks the bill synced (rule 6(ज) "Sync with IRD" is
     * written on CBMS success only); the state is re-derived from the logs,
     * so a status change in either direction is reflected.
     */
    public function refreshSync(CbmsInvoiceLog $log): ?MasterBill
    {
        if ($log->sale_id === null && $log->sales_return_id === null) {
            return null;
        }

        [$key, $id] = $log->sale_id !== null
            ? ['sale_id', (int) $log->sale_id]
            : ['sales_return_id', (int) $log->sales_return_id];

        $bill = MasterBill::withoutGlobalScopes()->where($key, $id)->first();

        if ($bill === null) {
            $document = $key === 'sale_id'
                ? Sale::withoutGlobalScopes()->find($id)
                : SalesReturn::withoutGlobalScopes()->find($id);

            return $document !== null ? $this->syncDocument($document) : null;
        }

        $bill->fill($this->cbmsAttributes($key, $id))->save();

        return $bill;
    }

    private function isIssuedSale(Sale $sale): bool
    {
        return $sale->invoice_number !== null && $sale->status !== 'draft';
    }

    private function isIssuedReturn(SalesReturn $return): bool
    {
        return $return->credit_note_number !== null
            && in_array($return->status, self::ISSUED_RETURN_STATUSES, true);
    }

    private function syncDocument(Model $document): ?MasterBill
    {
        return match (true) {
            $document instanceof Sale => $this->syncSale($document),
            $document instanceof SalesReturn => $this->syncReturn($document),
            default => null,
        };
    }

    private function resyncSale(int $saleId): void
    {
        $sale = Sale::withoutGlobalScopes()->find($saleId);

        if ($sale !== null) {
            $this->syncSale($sale, false);
        }
    }

    /**
     * @return 'sale_id'|'sales_return_id'|null
     */
    private function documentKey(Model $document): ?string
    {
        return match (true) {
            $document instanceof Sale => 'sale_id',
            $document instanceof SalesReturn => 'sales_return_id',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsert(string $key, int $id, array $attributes): MasterBill
    {
        return MasterBill::withoutGlobalScopes()->updateOrCreate([$key => $id], $attributes);
    }

    /**
     * Decision 1: the Schedule 5 Discount is EVERY discount on the bill - the
     * header discount plus each line's own - the same figure the printed
     * invoice shows (resources/views/pdf/sale.blade.php), so `amount`
     * reconciles with the printed gross. Lines are read from the table. They
     * are written after the sale row, so Sale::issue() must call syncSale()
     * once more after persistLines() (see MasterBillObserver).
     */
    private function saleDiscount(Sale $sale): Money
    {
        $lineDiscounts = SaleLine::query()
            ->where('sale_id', $sale->getKey())
            ->get(['id', 'discount_amount'])
            ->map(fn (SaleLine $line): Money => Money::of($line->discount_amount ?? '0'));

        return Money::of($sale->discount_amount ?? '0')->plus(Money::sum($lineDiscounts->all()));
    }

    /**
     * Decision 3: a bill is inactive when it was cancelled, replaced by a
     * live replacement bill, or fully credit-noted by a posted correction or
     * cancellation credit note (`credit_note_kind` set). An ordinary partial
     * return leaves it active. Precedence: cancelled, replaced, credit-noted.
     *
     * @return array{0: bool, 1: string|null, 2: mixed, 3: string|null}
     */
    private function saleActivity(Sale $sale): array
    {
        if ($sale->status === 'cancelled') {
            return [false, MasterBill::INACTIVE_CANCELLED, $sale->cancelled_at, $sale->cancel_reason];
        }

        $replacement = Sale::withoutGlobalScopes()
            ->where('replaces_sale_id', $sale->getKey())
            ->where('status', '!=', 'cancelled')
            ->first(['id', 'invoice_number', 'created_at']);

        if ($replacement !== null) {
            return [false, MasterBill::INACTIVE_REPLACED, $replacement->created_at, "Replaced by bill {$replacement->invoice_number}"];
        }

        $creditNote = SalesReturn::withoutGlobalScopes()
            ->where('sale_id', $sale->getKey())
            ->where('status', 'posted')
            ->whereNotNull('credit_note_kind')
            ->orderBy('id')
            ->first(['id', 'credit_note_number', 'reason', 'created_at']);

        if ($creditNote !== null) {
            $note = "Credit note {$creditNote->credit_note_number}".($creditNote->reason ? ": {$creditNote->reason}" : '');

            return [false, MasterBill::INACTIVE_CREDIT_NOTED, $creditNote->created_at, $note];
        }

        return [true, null, null, null];
    }

    /**
     * Decision 2: credit notes store POSITIVE amounts; `document_type`
     * carries the direction. A return stores no discount of its own - its
     * figures are already net of the original bill's discounts - so its
     * Discount is 0 and `amount` is the pre-VAT credited value. The export
     * share follows the original bill's export flag, as on the sale side.
     *
     * @return array<string, string>
     */
    private function creditNoteAttributes(SalesReturn $return, ?Sale $sale): array
    {
        $taxable = Money::of($return->taxable_amount ?? '0');
        $allNonTaxable = Money::of($return->nontaxable_amount ?? '0');
        $export = $sale !== null && $sale->is_export ? $allNonTaxable : Money::zero();
        $nonTaxable = $allNonTaxable->minus($export);
        $discount = Money::zero();

        return [
            'amount' => $taxable->plus($nonTaxable)->plus($export)->plus($discount)->toString(),
            'discount' => $discount->toString(),
            'taxable_amount' => $taxable->toString(),
            'non_taxable_amount' => $nonTaxable->toString(),
            'export_amount' => $export->toString(),
            'tax_amount' => Money::of($return->vat_amount ?? '0')->toString(),
            'total_amount' => Money::of($return->total ?? '0')->toString(),
        ];
    }

    /**
     * @return array{customer_name: string|null, customer_pan: string|null}
     */
    private function creditNoteCustomer(SalesReturn $return, ?Sale $sale): array
    {
        $name = $sale?->buyer_name;
        $pan = $sale?->buyer_pan;
        $customerId = $sale?->customer_id ?? $return->customer_id;

        if ($name === null && $customerId !== null) {
            $customer = Customer::query()->find($customerId, ['id', 'name', 'tpin']);
            $name = $customer?->name;
            $pan ??= $customer?->tpin;
        }

        return ['customer_name' => $name, 'customer_pan' => $pan];
    }

    /**
     * How the credit was settled. No refund voucher means the customer kept
     * it as account credit; otherwise the cash/bank split decides, and a
     * refund account with no split refunds everything through that account.
     */
    private function refundPaymentMethod(SalesReturn $return): string
    {
        if ($return->refund_journal_voucher_id === null) {
            return 'credit';
        }

        if ($return->refund_cash_amount === null && $return->refund_bank_amount === null) {
            return 'bank';
        }

        $cash = Money::of($return->refund_cash_amount ?? '0')->isPositive();
        $bank = Money::of($return->refund_bank_amount ?? '0')->isPositive();

        return match (true) {
            $cash && $bank => 'partial',
            $cash => 'cash',
            $bank => 'bank',
            default => 'credit',
        };
    }

    /**
     * @return array{bill_date: string, bill_date_bs: string, fiscal_year_bs: string}
     */
    private function dateAttributes(string $date): array
    {
        // adToBs() throws outside the supported calendar range, so a bad date
        // surfaces instead of storing an empty BS date.
        $bs = NepaliCalendar::adToBs($date);
        $fiscalStart = NepaliCalendar::fiscalYearStartBsYear($date);

        return [
            'bill_date' => $date,
            'bill_date_bs' => sprintf('%04d-%02d-%02d', $bs['year'], $bs['month'], $bs['day']),
            // Same YYYY.NNN form as cbms_invoice_logs.fiscal_year_bs (ird.md 16.3).
            'fiscal_year_bs' => sprintf('%04d.%03d', $fiscalStart, ($fiscalStart + 1) % 1000),
        ];
    }

    /**
     * @return array{entered_by_user_id: int|null, entered_by_name: string|null, entered_at: mixed}
     */
    private function enteredAttributes(Sale|SalesReturn $document): array
    {
        $userId = $document->created_by !== null ? (int) $document->created_by : null;

        return [
            'entered_by_user_id' => $userId,
            'entered_by_name' => $userId !== null ? User::query()->whereKey($userId)->value('name') : null,
            'entered_at' => $document->created_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printAttributes(Model $document): array
    {
        $logs = fn () => PrintLog::query()
            ->where('printable_type', $document->getMorphClass())
            ->where('printable_id', $document->getKey());

        $count = $logs()->count();

        if ($count === 0) {
            return [
                'is_bill_printed' => false,
                'print_count' => 0,
                'first_printed_at' => null,
                'printed_time' => null,
                'printed_by_user_id' => null,
                'printed_by_name' => null,
            ];
        }

        $latest = $logs()->orderByDesc('copy_number')->first(['id', 'printed_at', 'printed_by']);
        $printedBy = $latest?->printed_by;

        return [
            'is_bill_printed' => true,
            'print_count' => $count,
            'first_printed_at' => $logs()->orderBy('copy_number')->value('printed_at'),
            'printed_time' => $latest?->printed_at,
            'printed_by_user_id' => $printedBy,
            'printed_by_name' => $printedBy !== null ? User::query()->whereKey($printedBy)->value('name') : null,
        ];
    }

    /**
     * @return array{sync_with_ird: bool, synced_at: mixed, is_realtime: bool}
     */
    private function cbmsAttributes(string $key, int $id): array
    {
        $sent = CbmsInvoiceLog::query()
            ->where($key, $id)
            ->where('status', CbmsInvoiceLog::STATUS_SENT)
            ->orderByDesc('id')
            ->first(['id', 'sent_at']);

        return [
            'sync_with_ird' => $sent !== null,
            'synced_at' => $sent?->sent_at,
            'is_realtime' => $sent !== null && self::SENT_IS_REALTIME,
        ];
    }

    private function dateString(mixed $date): string
    {
        return Carbon::parse($date)->toDateString();
    }
}
