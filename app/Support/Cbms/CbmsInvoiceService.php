<?php

namespace App\Support\Cbms;

use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Sale;
use App\Models\SalesReturn;
use Illuminate\Contracts\Encryption\DecryptException;
use InvalidArgumentException;

/**
 * Queues sales documents for IRD CBMS: one cbms_invoice_logs row per sale
 * (bill) or posted sales return (billreturn), holding a frozen snapshot of
 * what will be reported. This class never talks to IRD.
 *
 * Queueing rules:
 *  - Nothing is queued unless the company has both ird_mode_enabled and
 *    cbms_enabled (null is returned).
 *  - Idempotent: an existing log for the document is returned untouched;
 *    creation goes through createOrFirst on the unique sale_id /
 *    sales_return_id index, so two concurrent callers still end up with one
 *    row (the loser re-reads the winner's row).
 *  - Only issued documents are queued: a sale with status 'posted', a sales
 *    return with status 'posted'. Pending/rejected/cancelled returns and
 *    cancelled sales without a log return null.
 *  - Problems a person must fix park the log as 'needs_review' with an
 *    error_message instead of 'pending': empty seller PAN, unlinked return,
 *    missing/over-long invoice or reference number, a date outside the BS
 *    calendar, an over-long buyer PAN.
 *  - A credit note whose original bill is not yet 'sent' is still queued as
 *    'pending'; ordering is the send step's job.
 *
 * What the next chunk (claim / send / job / commands) must do:
 *  1. Claim: atomically move 'pending' (or retryable 'failed') to 'syncing'
 *     with a fresh claim_token + claimed_at via a conditional UPDATE
 *     (WHERE id = ? AND status = ?), never read-then-write - SQLite tests
 *     cannot prove lockForUpdate(). Claims older than 30 minutes go to
 *     'failed' and are never auto-resent.
 *  2. Before sending, re-check the document: a sale that was cancelled
 *     while its log was still pending goes to 'skipped'; a pending sale that
 *     was amended in place (Sale::amend keeps the row and number) must be
 *     re-snapshotted, so rebuild the payload from the live document with
 *     CbmsPayloadBuilder at claim time and refresh the snapshot columns.
 *  3. A billreturn may only be sent once its original sale's log is 'sent';
 *     otherwise leave it pending (the hourly run sends only billreturns).
 *  4. Merge credentials: ['username', 'password', 'seller_pan'] from
 *     credentialsFor() + payload; when credentialsFor() is null, do not send
 *     (leave pending / mark failed with a clear message).
 *  5. Set isrealtime from cbms_sync_mode at send time and refresh
 *     datetimeClient per attempt (pass both to the builder).
 *  6. Encode with CbmsPayloadBuilder::toJson() (never json_encode: amounts
 *     must be bare JSON numbers without passing through float).
 *  7. Store request_payload WITHOUT username/password, the response body,
 *     last_response_code, attempts+1, sent_at; finalize only WHERE
 *     claim_token matches. 200 -> sent; CbmsResult::needsReview() ->
 *     needs_review; shouldRetry() -> failed (retryable); anything else ->
 *     failed. Then Sale::isSentToIrd() can read "log status = sent".
 */
class CbmsInvoiceService
{
    public const MAX_NUMBER_LENGTH = 64;

    public const MAX_PAN_LENGTH = 32;

    public const MAX_TEXT_LENGTH = 255;

    public function __construct(private readonly CbmsPayloadBuilder $builder) {}

    /**
     * Whether this company reports to CBMS at all.
     */
    public function isEnabledFor(CompanySetting $settings): bool
    {
        return (bool) $settings->ird_mode_enabled && (bool) $settings->cbms_enabled;
    }

    /**
     * Queue a sale invoice for POST /api/bill.
     */
    public function queueInvoice(Sale $sale): ?CbmsInvoiceLog
    {
        $settings = CompanySetting::current();

        if (! $this->isEnabledFor($settings) || ! $sale->exists) {
            return null;
        }

        $existing = CbmsInvoiceLog::query()->where('sale_id', $sale->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        if ($sale->status !== 'posted') {
            return null;
        }

        return CbmsInvoiceLog::query()->createOrFirst(
            ['sale_id' => $sale->getKey()],
            fn (): array => $this->saleAttributes($sale, $settings),
        );
    }

    /**
     * Queue a posted sales return (credit note) for POST /api/billreturn.
     */
    public function queueBillReturn(SalesReturn $return): ?CbmsInvoiceLog
    {
        $settings = CompanySetting::current();

        if (! $this->isEnabledFor($settings) || ! $return->exists) {
            return null;
        }

        $existing = CbmsInvoiceLog::query()->where('sales_return_id', $return->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        if ($return->status !== 'posted') {
            return null;
        }

        return CbmsInvoiceLog::query()->createOrFirst(
            ['sales_return_id' => $return->getKey()],
            fn (): array => $this->returnAttributes($return, $settings),
        );
    }

    /**
     * The company's CBMS login, or null when username, password or seller
     * PAN is missing, or the stored password can no longer be decrypted
     * (app key changed).
     */
    public function credentialsFor(CompanySetting $settings): ?CbmsCredentials
    {
        $username = trim((string) $settings->cbms_username);
        $sellerPan = trim((string) $settings->pan_vat_number);

        if ($username === '' || $sellerPan === '' || ! $settings->hasCbmsPassword()) {
            return null;
        }

        try {
            $password = (string) $settings->cbms_password;
        } catch (DecryptException) {
            return null;
        }

        if ($password === '') {
            return null;
        }

        $baseUrl = config('services.cbms.base_url');

        return new CbmsCredentials($username, $password, $sellerPan, is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function saleAttributes(Sale $sale, CompanySetting $settings): array
    {
        $invoiceNumber = trim((string) $sale->invoice_number);
        $base = [
            'document_type' => CbmsInvoiceLog::DOCUMENT_BILL,
            'sale_id' => $sale->getKey(),
            'seller_pan' => $this->sellerPan($settings),
            'attempts' => 0,
        ];

        try {
            $payload = $this->builder->forSale($sale);
        } catch (InvalidArgumentException $exception) {
            return $base + $this->unbuildableSnapshot($invoiceNumber, $sale->buyer_name, $sale->buyer_pan, $exception);
        }

        $problem = $this->sellerPanProblem($settings)
            ?? $this->numberProblem($invoiceNumber, 'Invoice number')
            ?? $this->buyerPanProblem($payload['buyer_pan']);

        return $base + $this->snapshot($payload) + [
            'invoice_number' => mb_substr($invoiceNumber, 0, self::MAX_NUMBER_LENGTH),
            'invoice_date_bs' => (string) $payload['invoice_date'],
        ] + $this->statusFields($problem);
    }

    /**
     * @return array<string, mixed>
     */
    private function returnAttributes(SalesReturn $return, CompanySetting $settings): array
    {
        $creditNoteNumber = trim((string) $return->credit_note_number);
        $base = [
            'document_type' => CbmsInvoiceLog::DOCUMENT_BILL_RETURN,
            'sales_return_id' => $return->getKey(),
            'seller_pan' => $this->sellerPan($settings),
            'attempts' => 0,
        ];

        try {
            $payload = $this->builder->forSalesReturn($return);
        } catch (InvalidArgumentException $exception) {
            return $base + $this->unbuildableSnapshot($creditNoteNumber, null, null, $exception) + [
                'credit_note_number' => $creditNoteNumber === '' ? null : mb_substr($creditNoteNumber, 0, self::MAX_NUMBER_LENGTH),
            ];
        }

        $isUnlinked = (bool) $return->is_unlinked || $return->sale_id === null;
        $reference = $payload['ref_invoice_number'];

        $problem = $this->sellerPanProblem($settings)
            ?? ($isUnlinked ? 'Unlinked return cannot reference an invoice; it cannot be reported to IRD as a credit note.' : null)
            ?? ($reference === null ? 'The original sale of this return is missing or has no invoice number.' : null)
            ?? $this->numberProblem((string) $reference, 'Reference invoice number')
            ?? $this->numberProblem($creditNoteNumber, 'Credit note number')
            ?? $this->buyerPanProblem($payload['buyer_pan']);

        return $base + $this->snapshot($payload) + [
            'invoice_number' => mb_substr($creditNoteNumber, 0, self::MAX_NUMBER_LENGTH),
            'invoice_date_bs' => (string) $payload['credit_note_date'],
            'ref_invoice_number' => $reference === null ? null : mb_substr((string) $reference, 0, self::MAX_NUMBER_LENGTH),
            'credit_note_number' => mb_substr($creditNoteNumber, 0, self::MAX_NUMBER_LENGTH),
            'credit_note_date_bs' => (string) $payload['credit_note_date'],
            'reason_for_return' => $this->nullableText($payload['reason_for_return']),
        ] + $this->statusFields($problem);
    }

    /**
     * Snapshot columns shared by both document types, copied from the
     * payload so the log records exactly what the builder produced.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function snapshot(array $payload): array
    {
        return [
            'fiscal_year_bs' => (string) $payload['fiscal_year'],
            'buyer_name' => $this->nullableText($payload['buyer_name']),
            'buyer_pan' => $this->nullablePan($payload['buyer_pan']),
            'total_sales' => $payload['total_sales'],
            'taxable_sales_vat' => $payload['taxable_sales_vat'],
            'vat' => $payload['vat'],
            'tax_exempted_sales' => $payload['tax_exempted_sales'],
            'export_sales' => $payload['export_sales'],
        ];
    }

    /**
     * Minimal row for a document whose payload could not be built (no date,
     * or a date outside the BS calendar): parked for a person to look at.
     * Amounts keep their column defaults (0.00).
     *
     * @return array<string, mixed>
     */
    private function unbuildableSnapshot(string $number, mixed $buyerName, mixed $buyerPan, InvalidArgumentException $exception): array
    {
        return [
            'invoice_number' => mb_substr($number, 0, self::MAX_NUMBER_LENGTH),
            'invoice_date_bs' => '',
            'fiscal_year_bs' => '',
            'buyer_name' => $this->nullableText($buyerName),
            'buyer_pan' => $this->nullablePan($buyerPan),
        ] + $this->statusFields($exception->getMessage());
    }

    /**
     * @return array{status: string, error_message: string|null}
     */
    private function statusFields(?string $problem): array
    {
        return [
            'status' => $problem === null ? CbmsInvoiceLog::STATUS_PENDING : CbmsInvoiceLog::STATUS_NEEDS_REVIEW,
            'error_message' => $problem,
        ];
    }

    private function sellerPan(CompanySetting $settings): ?string
    {
        $pan = trim((string) $settings->pan_vat_number);

        return $pan === '' ? null : mb_substr($pan, 0, self::MAX_PAN_LENGTH);
    }

    private function sellerPanProblem(CompanySetting $settings): ?string
    {
        return $this->sellerPan($settings) === null
            ? 'Seller PAN/VAT number is not set in company settings; the document cannot be reported to IRD.'
            : null;
    }

    private function numberProblem(string $number, string $label): ?string
    {
        if ($number === '') {
            return "{$label} is empty; the document cannot be reported to IRD.";
        }

        if (mb_strlen($number) > self::MAX_NUMBER_LENGTH) {
            return "{$label} is longer than ".self::MAX_NUMBER_LENGTH.' characters; the document cannot be reported to IRD.';
        }

        return null;
    }

    private function buyerPanProblem(mixed $buyerPan): ?string
    {
        return mb_strlen(trim((string) $buyerPan)) > self::MAX_PAN_LENGTH
            ? 'Buyer PAN is longer than '.self::MAX_PAN_LENGTH.' characters; check the customer record.'
            : null;
    }

    private function nullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, self::MAX_TEXT_LENGTH);
    }

    private function nullablePan(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, self::MAX_PAN_LENGTH);
    }
}
