<?php

namespace App\Support\Cbms;

/**
 * Deterministic stand-in for IRD. Makes no network calls.
 *
 *  - username 'wrong' -> 100 (credentials mismatch).
 *  - bill whose invoice_number was already accepted by this instance -> 101.
 *  - bill return whose ref_invoice_number was never accepted here -> 105.
 *  - payload missing its invoice number / reference -> 104 (failure).
 *  - anything else -> 200.
 *
 * State lives only in this instance, so bind it as a singleton if one run
 * must remember what an earlier send accepted.
 */
class SimulationCbmsClient implements CbmsClientContract
{
    public const WRONG_USERNAME = 'wrong';

    /**
     * @var array<string, true>
     */
    private array $sentInvoiceNumbers = [];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        if ($credentials->username === self::WRONG_USERNAME) {
            return CbmsResult::fromCode(100, CbmsResult::DOCUMENT_BILL);
        }

        $invoiceNumber = $this->stringValue($payload, 'invoice_number');

        if ($invoiceNumber === null) {
            return CbmsResult::fromCode(104, CbmsResult::DOCUMENT_BILL);
        }

        $key = $this->memoryKey($credentials, $invoiceNumber);

        if (isset($this->sentInvoiceNumbers[$key])) {
            return CbmsResult::fromCode(101, CbmsResult::DOCUMENT_BILL);
        }

        $this->sentInvoiceNumbers[$key] = true;

        return CbmsResult::fromCode(200, CbmsResult::DOCUMENT_BILL);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendReturn(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        if ($credentials->username === self::WRONG_USERNAME) {
            return CbmsResult::fromCode(100, CbmsResult::DOCUMENT_BILL_RETURN);
        }

        $referenced = $this->stringValue($payload, 'ref_invoice_number');

        if ($referenced === null) {
            return CbmsResult::fromCode(104, CbmsResult::DOCUMENT_BILL_RETURN);
        }

        if (! isset($this->sentInvoiceNumbers[$this->memoryKey($credentials, $referenced)])) {
            return CbmsResult::fromCode(105, CbmsResult::DOCUMENT_BILL_RETURN);
        }

        return CbmsResult::fromCode(200, CbmsResult::DOCUMENT_BILL_RETURN);
    }

    /**
     * Scope remembered numbers to the seller so two companies sharing one
     * long-lived worker process never collide on the same invoice number.
     */
    private function memoryKey(CbmsCredentials $credentials, string $invoiceNumber): string
    {
        return $credentials->sellerPan.'|'.$invoiceNumber;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringValue(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
