<?php

namespace App\Support\Cbms;

/**
 * Talks to the IRD CBMS API (or a stand-in for it).
 *
 * Implementations never throw for an IRD answer: every outcome, including an
 * unreachable endpoint or an unreadable body, comes back as a CbmsResult so the
 * caller can decide whether to retry, fail or park the document for review.
 * Payload amounts are exact decimal strings, never floats.
 */
interface CbmsClientContract
{
    /**
     * POST /api/bill - report a sales invoice.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload, CbmsCredentials $credentials): CbmsResult;

    /**
     * POST /api/billreturn - report a credit note against an earlier bill.
     *
     * @param  array<string, mixed>  $payload
     */
    public function sendReturn(array $payload, CbmsCredentials $credentials): CbmsResult;
}
