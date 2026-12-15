<?php

namespace App\Support\Cbms;

use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Billing\MasterBillSync;
use App\Support\Branches\BranchContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Sends queued cbms_invoice_logs rows to IRD CBMS. CbmsInvoiceService queues
 * (frozen snapshot, status 'pending'); this class claims, re-checks, sends and
 * finalizes. Callers (job, hooks, artisan commands) use only the public API:
 *
 *  - sendLog(int $logId): ?CbmsInvoiceLog - one 'pending' row, full path.
 *    null only when the row does not exist; otherwise the fresh row in its
 *    final state. Never throws for an IRD/transport outcome or for an
 *    unexpected error after the claim (that is report()ed and recorded as
 *    'failed'). A database error while claiming may still propagate.
 *  - retryFailed(int $logId): ?CbmsInvoiceLog - person-triggered retry of one
 *    'failed' or 'needs_review' row. Claims it straight from that status,
 *    re-snapshots from the live document and re-runs the queue-time checks,
 *    then follows the same path as sendLog. A row whose problem is still
 *    there stays 'needs_review' with a fresh message; a credit note whose
 *    bill is not sent yet goes back to 'pending'.
 *  - sendPending(int $limit = 100, ?string $documentType = null): array -
 *    recoverStaleClaims() first, then sendLog() on 'pending' rows oldest
 *    first (bills before billreturns when no type is given). Returns
 *    array{sent, failed, needs_review, skipped, deferred, total}; 'deferred'
 *    counts rows left 'pending' (waiting for their bill, CBMS switched off)
 *    or claimed by another worker. After MAX_CONSECUTIVE_UNREACHABLE sends
 *    in a row end unreachable the run stops (logged as a warning); the rows
 *    not reached stay 'pending', untouched and uncounted, for the next run.
 *    Attempt counting is unchanged: only the rows actually sent count one.
 *  - recoverStaleClaims(int $minutes = 30): int - 'syncing' rows claimed
 *    more than $minutes ago become 'failed' with STALE_CLAIM_MARKER. They are
 *    never auto-resent: the lost attempt may have reached IRD.
 *  - requeueRetryable(int $maxAttempts = 5): int - 'failed' rows whose
 *    failure was a transport failure (CbmsResult unreachable) and that have
 *    fewer than $maxAttempts attempts go back to 'pending'.
 *
 * State transitions (every write is ONE conditional UPDATE, never
 * read-then-write; SQLite tests cannot prove lockForUpdate()):
 *
 *   claim     pending -> syncing (sendLog), failed|needs_review -> syncing
 *             (retryFailed). WHERE id = ? AND status IN (...). 'sent' and
 *             'skipped' are never claimable, so a sent row is never re-sent.
 *   finalize  syncing -> sent | needs_review | failed | skipped, or back to
 *             pending (release). WHERE id = ? AND status = 'syncing' AND
 *             claim_token = ?, so a claim recovered as stale meanwhile is
 *             never overwritten (a lost finalize is logged as a warning).
 *   recover   syncing (claimed_at older than N minutes) -> failed.
 *   requeue   failed (transport failure, attempts < max) -> pending.
 *
 * After the claim, in order:
 *  1. Company no longer has ird_mode_enabled + cbms_enabled: release to
 *     pending, nothing sent.
 *  2. Live document re-check: row gone, sale not 'posted' (cancelled), or
 *     return not 'posted': 'skipped'.
 *  3. Payload rebuilt from the live document (an in-place amended sale keeps
 *     its row and number), the snapshot columns refreshed from it, and the
 *     queue-time checks (seller PAN, numbers, buyer PAN, unlinked return)
 *     re-run: a problem parks the row as 'needs_review'. A payload that
 *     cannot be built (missing/out-of-range date, bad amount) also parks it.
 *  4. billreturn: the original sale's log must be 'sent'; otherwise release
 *     to pending (attempts unchanged) so the next run retries.
 *  5. No usable credentials: 'failed' with CREDENTIALS_MISSING_MARKER,
 *     attempts unchanged, nothing sent. requeueRetryable() leaves these alone;
 *     the cbms:retry-failed and cbms:sync-nightly commands requeue them once
 *     credentialsFor() works again.
 *  6. Send: isrealtime from company_settings.cbms_sync_mode ('realtime' ->
 *     true, anything else -> false), a fresh datetimeClient per attempt, and
 *     username/password/seller_pan merged in for the client call only. No DB
 *     transaction or row lock is held during the HTTP call.
 *  7. Finalize: request_payload stored WITHOUT username/password (amounts
 *     stay decimal strings - the array cast JSON-encodes strings as strings),
 *     response_body, last_response_code (the IRD integer code, never the
 *     HTTP status), attempts + 1, sent_at on success, claim cleared.
 *     Success -> sent; needsReview() -> needs_review; shouldRetry() ->
 *     failed with UNREACHABLE_MARKER (requeueable); credentials mismatch and
 *     every other IRD answer -> failed (final until a person retries).
 *
 * The CBMS password is never stored or logged: it lives only in the array
 * handed to the client, and every stored message/body is scrubbed of it.
 */
class CbmsSendService
{
    /**
     * Error-message prefixes. Written and matched only through these
     * constants. No '%' or '_' in them: they are used in LIKE prefixes.
     */
    public const STALE_CLAIM_MARKER = 'Claim expired';

    public const CREDENTIALS_MISSING_MARKER = 'CBMS credentials are missing';

    public const UNREACHABLE_MARKER = 'IRD CBMS could not be reached';

    public const SEND_UNCERTAIN_MARKER = 'Send outcome unknown';

    public const UNEXPECTED_ERROR_MARKER = 'Unexpected error before sending';

    public const SYNC_MODE_REALTIME = 'realtime';

    public const DEFAULT_STALE_MINUTES = 30;

    public const DEFAULT_MAX_ATTEMPTS = 5;

    /**
     * sendPending() stops after this many sends in a row end unreachable:
     * with IRD down each one waits for the full client timeout, which would
     * otherwise stall the run (and every tenant after this one).
     */
    public const MAX_CONSECUTIVE_UNREACHABLE = 3;

    private const MAX_MESSAGE_LENGTH = 1000;

    private const MAX_EXCERPT_LENGTH = 200;

    public function __construct(
        private readonly CbmsClientContract $client,
        private readonly CbmsInvoiceService $invoices,
        private readonly CbmsPayloadBuilder $builder,
    ) {}

    /**
     * Claim and send one 'pending' log. See the class docblock.
     */
    public function sendLog(int $logId): ?CbmsInvoiceLog
    {
        return $this->claimAndProcess($logId, [CbmsInvoiceLog::STATUS_PENDING]);
    }

    /**
     * Person-triggered retry of one 'failed' or 'needs_review' log.
     */
    public function retryFailed(int $logId): ?CbmsInvoiceLog
    {
        return $this->claimAndProcess($logId, [CbmsInvoiceLog::STATUS_FAILED, CbmsInvoiceLog::STATUS_NEEDS_REVIEW]);
    }

    /**
     * @return array{sent: int, failed: int, needs_review: int, skipped: int, deferred: int, total: int}
     */
    public function sendPending(int $limit = 100, ?string $documentType = null): array
    {
        $this->recoverStaleClaims();

        $counts = ['sent' => 0, 'failed' => 0, 'needs_review' => 0, 'skipped' => 0, 'deferred' => 0, 'total' => 0];

        $query = CbmsInvoiceLog::query()->where('status', CbmsInvoiceLog::STATUS_PENDING);

        if ($documentType !== null) {
            $query->where('document_type', $documentType);
        } else {
            $query->orderByRaw('CASE WHEN document_type = ? THEN 0 ELSE 1 END', [CbmsInvoiceLog::DOCUMENT_BILL]);
        }

        // updated_at first: a credit note waiting for its original bill is
        // released back to pending every run (which touches updated_at), so it
        // rotates to the back instead of starving newer, sendable rows.
        $ids = $query->orderBy('updated_at')->orderBy('id')->limit(max(0, $limit))->pluck('id')->values();
        $consecutiveUnreachable = 0;

        foreach ($ids as $index => $id) {
            $log = $this->sendLog((int) $id);

            $key = match ($log?->status) {
                CbmsInvoiceLog::STATUS_SENT => 'sent',
                CbmsInvoiceLog::STATUS_FAILED => 'failed',
                CbmsInvoiceLog::STATUS_NEEDS_REVIEW => 'needs_review',
                CbmsInvoiceLog::STATUS_SKIPPED => 'skipped',
                default => 'deferred',
            };

            $counts[$key]++;
            $counts['total']++;

            $consecutiveUnreachable = $log !== null && $this->endedUnreachable($log) ? $consecutiveUnreachable + 1 : 0;

            if ($consecutiveUnreachable >= self::MAX_CONSECUTIVE_UNREACHABLE) {
                $remaining = $ids->count() - $index - 1;

                if ($remaining > 0) {
                    Log::warning('IRD CBMS unreachable for several sends in a row; stopping this run for the tenant. The remaining logs stay pending for the next run.', [
                        'tenant_id' => tenant()?->getTenantKey(),
                        'consecutive_unreachable' => $consecutiveUnreachable,
                        'remaining_pending' => $remaining,
                    ]);
                }

                break;
            }
        }

        return $counts;
    }

    /**
     * Whether this send ended as a transport failure (CbmsResult
     * unreachable): the same positive match requeueRetryable() uses.
     */
    private function endedUnreachable(CbmsInvoiceLog $log): bool
    {
        return $log->status === CbmsInvoiceLog::STATUS_FAILED
            && $log->last_response_code === null
            && str_starts_with((string) $log->error_message, self::UNREACHABLE_MARKER);
    }

    /**
     * Fail 'syncing' rows whose claim is older than $minutes (or has no
     * claimed_at at all). claimed_at is kept as evidence of when the lost
     * attempt started; attempts is unchanged.
     */
    public function recoverStaleClaims(int $minutes = self::DEFAULT_STALE_MINUTES): int
    {
        $minutes = max(1, $minutes);
        $cutoff = now()->subMinutes($minutes);

        return CbmsInvoiceLog::query()
            ->where('status', CbmsInvoiceLog::STATUS_SYNCING)
            ->where(fn ($query) => $query->whereNull('claimed_at')->orWhere('claimed_at', '<', $cutoff))
            ->update([
                'status' => CbmsInvoiceLog::STATUS_FAILED,
                'claim_token' => null,
                'error_message' => self::STALE_CLAIM_MARKER." after {$minutes} minutes; the document may or may not have reached IRD - check before resending.",
            ]);
    }

    /**
     * Move transport failures back to 'pending'. Matching is positive (the
     * UNREACHABLE_MARKER prefix with no IRD code) rather than "code is null
     * and not one of the other markers": an unreadable IRD answer also has no
     * code but is an IRD answer and therefore final.
     */
    public function requeueRetryable(int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS): int
    {
        return CbmsInvoiceLog::query()
            ->where('status', CbmsInvoiceLog::STATUS_FAILED)
            ->whereNull('last_response_code')
            ->where('error_message', 'like', self::UNREACHABLE_MARKER.'%')
            ->where('error_message', 'not like', self::STALE_CLAIM_MARKER.'%')
            ->where('error_message', 'not like', self::CREDENTIALS_MISSING_MARKER.'%')
            ->where('attempts', '<', $maxAttempts)
            ->update(['status' => CbmsInvoiceLog::STATUS_PENDING]);
    }

    /**
     * @param  list<string>  $claimableStatuses
     */
    private function claimAndProcess(int $logId, array $claimableStatuses): ?CbmsInvoiceLog
    {
        $log = CbmsInvoiceLog::query()->find($logId);

        if ($log === null) {
            return null;
        }

        $token = (string) Str::uuid();

        $claimed = CbmsInvoiceLog::query()
            ->whereKey($logId)
            ->whereIn('status', $claimableStatuses)
            ->update([
                'status' => CbmsInvoiceLog::STATUS_SYNCING,
                'claim_token' => $token,
                'claimed_at' => now(),
            ]);

        if ($claimed === 0) {
            return $log->fresh() ?? $log;
        }

        $log->refresh();
        $sendStarted = false;
        $credentials = null;

        try {
            $this->process($log, $token, $sendStarted, $credentials);
        } catch (Throwable $exception) {
            $this->recordUnexpected($logId, $token, $exception, $sendStarted, $credentials);
        }

        return $log->fresh() ?? $log;
    }

    /**
     * Steps 1-7 of the class docblock for a row this call has claimed.
     */
    private function process(CbmsInvoiceLog $log, string $token, bool &$sendStarted, ?CbmsCredentials &$credentials): void
    {
        $settings = CompanySetting::current();

        if (! $this->invoices->isEnabledFor($settings)) {
            $this->release($log, $token, 'CBMS reporting is switched off for this company; the document stays queued and was not sent.');

            return;
        }

        $isReturn = $log->document_type === CbmsInvoiceLog::DOCUMENT_BILL_RETURN;
        $isRealtime = strtolower(trim((string) $settings->cbms_sync_mode)) === self::SYNC_MODE_REALTIME;
        $clientTime = now();

        // The document is read under its row lock and the payload is built
        // before the lock is released. An amend/edit holds the same lock for
        // its whole transaction, so the claim waits for it and reads the
        // committed figures; once the log is 'syncing' Sale::amend() refuses
        // to start. Together they stop IRD receiving pre-edit amounts. The
        // lock is released before the HTTP call.
        try {
            [$document, $payload] = DB::transaction(function () use ($log, $isReturn, $isRealtime, $clientTime): array {
                $document = $this->liveDocument($log, $isReturn, true);

                if ($document === null || $document->status !== 'posted') {
                    return [$document, null];
                }

                return [$document, BranchContext::unrestricted(fn (): array => $document instanceof SalesReturn
                    ? $this->builder->forSalesReturn($document, $isRealtime, $clientTime)
                    : $this->builder->forSale($document, $isRealtime, $clientTime))];
            });
        } catch (InvalidArgumentException $exception) {
            $this->finalizeWithoutSend($log, $token, CbmsInvoiceLog::STATUS_NEEDS_REVIEW, $this->clip($exception->getMessage()));

            return;
        }

        if ($document === null) {
            $label = $isReturn ? 'sales return' : 'sale';
            $this->finalizeWithoutSend($log, $token, CbmsInvoiceLog::STATUS_SKIPPED, "The {$label} for this log no longer exists; nothing was sent to IRD.");

            return;
        }

        if ($document->status !== 'posted') {
            $message = $isReturn
                ? "The sales return is no longer posted (status: {$document->status}); nothing was sent to IRD."
                : "The sale was cancelled before it was reported (status: {$document->status}); nothing was sent to IRD.";
            $this->finalizeWithoutSend($log, $token, CbmsInvoiceLog::STATUS_SKIPPED, $message);

            return;
        }

        [$snapshot, $problem] = $document instanceof SalesReturn
            ? $this->returnSnapshot($document, $payload, $settings)
            : $this->saleSnapshot($document, $payload, $settings);

        if ($problem !== null) {
            $this->finalizeWithoutSend($log, $token, CbmsInvoiceLog::STATUS_NEEDS_REVIEW, $problem, $snapshot);

            return;
        }

        if ($document instanceof SalesReturn) {
            $originalStatus = CbmsInvoiceLog::query()->where('sale_id', $document->sale_id)->value('status');

            if ($originalStatus !== CbmsInvoiceLog::STATUS_SENT) {
                $state = is_string($originalStatus) ? "its log is '{$originalStatus}'" : 'it has no CBMS log';
                $this->release($log, $token, "Waiting for the original bill to be reported to IRD first ({$state}).", $snapshot);

                return;
            }
        }

        $credentials = $this->invoices->credentialsFor($settings);

        if ($credentials === null) {
            $this->finalizeWithoutSend(
                $log,
                $token,
                CbmsInvoiceLog::STATUS_FAILED,
                self::CREDENTIALS_MISSING_MARKER.': set the CBMS username, password and seller PAN for this company, then retry. Nothing was sent to IRD.',
                $snapshot,
            );

            return;
        }

        $stored = ['seller_pan' => $credentials->sellerPan] + $payload;

        /* Encoded before the send, so an encoding error can never strike after IRD has accepted the document. */
        $encodedPayload = (new CbmsInvoiceLog)->forceFill(['request_payload' => $stored])->getAttributes()['request_payload'];

        $sendStarted = true;
        $result = $this->sendToClient($payload, $credentials, $isReturn);

        $this->finalizeAfterSend($log, $token, $result, $encodedPayload, $snapshot, $credentials, $isReturn);
    }

    /**
     * The only place the password is read. The wire array never leaves this
     * method except into the client.
     *
     * @param  array<string, mixed>  $payload
     */
    private function sendToClient(array $payload, CbmsCredentials $credentials, bool $isReturn): CbmsResult
    {
        $wire = [
            'username' => $credentials->username,
            'password' => $credentials->password(),
            'seller_pan' => $credentials->sellerPan,
        ] + $payload;

        return $isReturn
            ? $this->client->sendReturn($wire, $credentials)
            : $this->client->send($wire, $credentials);
    }

    private function liveDocument(CbmsInvoiceLog $log, bool $isReturn, bool $lock = false): Sale|SalesReturn|null
    {
        $id = $isReturn ? $log->sales_return_id : $log->sale_id;

        if ($id === null) {
            return null;
        }

        return BranchContext::unrestricted(function () use ($isReturn, $id, $lock): Sale|SalesReturn|null {
            $query = $isReturn ? SalesReturn::query() : Sale::query();

            return ($lock ? $query->lockForUpdate() : $query)->find($id);
        });
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function finalizeAfterSend(
        CbmsInvoiceLog $log,
        string $token,
        CbmsResult $result,
        string $encodedPayload,
        array $snapshot,
        CbmsCredentials $credentials,
        bool $isReturn,
    ): void {
        [$status, $message] = $this->outcome($result, $credentials, $isReturn, $snapshot);
        $code = $result->code !== null && $result->code >= 0 && $result->code <= 65535 ? $result->code : null;
        $body = $this->scrub($result->rawBody, $credentials);

        $values = $snapshot + [
            'status' => $status,
            'request_payload' => $encodedPayload,
            'response_body' => $body === '' ? null : $body,
            'last_response_code' => $code,
            'error_message' => $message,
            'claim_token' => null,
            'claimed_at' => null,
        ];

        if ($status === CbmsInvoiceLog::STATUS_SENT) {
            $values['sent_at'] = now();
        }

        $affected = CbmsInvoiceLog::query()
            ->whereKey($log->getKey())
            ->where('status', CbmsInvoiceLog::STATUS_SYNCING)
            ->where('claim_token', $token)
            ->increment('attempts', 1, $values);

        if ($affected === 0) {
            Log::warning('CBMS send finished after its claim was lost; the result was not recorded.', [
                'cbms_invoice_log_id' => $log->getKey(),
                'outcome' => $result->outcome,
                'code' => $result->code,
            ]);

            return;
        }

        if ($status === CbmsInvoiceLog::STATUS_SENT) {
            $this->refreshMasterBill($log->getKey());
        }
    }

    /**
     * The status writes above are query-builder updates, so no model event
     * fires and MasterBillObserver never sees them: refresh the Schedule 5
     * "Sync with IRD" columns by hand. Best-effort - it must never undo or
     * obscure the send record.
     */
    private function refreshMasterBill(mixed $logId): void
    {
        try {
            $fresh = CbmsInvoiceLog::query()->find($logId);

            if ($fresh !== null) {
                app(MasterBillSync::class)->refreshSync($fresh);
            }
        } catch (Throwable $e) {
            $this->safeReport($e);
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{0: string, 1: string|null}
     */
    private function outcome(CbmsResult $result, CbmsCredentials $credentials, bool $isReturn, array $snapshot): array
    {
        $code = $result->code !== null ? " (code {$result->code})" : '';
        $excerpt = $this->excerpt($result->rawBody, $credentials);

        if ($result->isSuccess()) {
            return [CbmsInvoiceLog::STATUS_SENT, null];
        }

        if ($result->needsReview()) {
            // On /billreturn only 105 means "referenced bill not found"; 101 is
            // a conflict whose meaning differs between endpoints, so it gets a
            // neutral message that never claims the bill is missing.
            $message = match (true) {
                ! $isReturn => 'IRD says this bill number was already reported'.$code.'; check the IRD portal before retrying.',
                $result->code === 105 => 'IRD cannot find the referenced bill '.($snapshot['ref_invoice_number'] ?? '').$code.'; check that the original bill reached IRD before retrying.',
                default => 'IRD reported a conflict'.$code.'; verify on the IRD portal whether the credit note already exists before marking it as sent.',
            };

            return [CbmsInvoiceLog::STATUS_NEEDS_REVIEW, $message];
        }

        if ($result->shouldRetry()) {
            $http = $result->httpStatus !== null ? " (HTTP {$result->httpStatus})" : '';

            return [CbmsInvoiceLog::STATUS_FAILED, $this->clip(self::UNREACHABLE_MARKER.$http.'; will be retried automatically. '.$excerpt)];
        }

        if ($result->outcome === CbmsResult::OUTCOME_CREDENTIALS_MISMATCH) {
            return [CbmsInvoiceLog::STATUS_FAILED, 'IRD rejected the CBMS username, password or seller PAN'.$code.'; fix the company CBMS credentials, then retry.'];
        }

        $message = $result->code !== null
            ? 'IRD rejected the document'.$code.'.'
            : 'IRD answered with something that is not a CBMS code'.($result->httpStatus !== null ? " (HTTP {$result->httpStatus})" : '').'. '.$excerpt;

        return [CbmsInvoiceLog::STATUS_FAILED, $this->clip($message)];
    }

    /**
     * Write a terminal state (or needs_review) without sending; attempts
     * unchanged because nothing reached IRD.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function finalizeWithoutSend(CbmsInvoiceLog $log, string $token, string $status, string $message, array $snapshot = []): void
    {
        CbmsInvoiceLog::query()
            ->whereKey($log->getKey())
            ->where('status', CbmsInvoiceLog::STATUS_SYNCING)
            ->where('claim_token', $token)
            ->update($snapshot + [
                'status' => $status,
                'error_message' => $message,
                'claim_token' => null,
                'claimed_at' => null,
            ]);
    }

    /**
     * Hand the row back to 'pending' without an attempt.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function release(CbmsInvoiceLog $log, string $token, string $message, array $snapshot = []): void
    {
        $this->finalizeWithoutSend($log, $token, CbmsInvoiceLog::STATUS_PENDING, $message, $snapshot);
    }

    /**
     * Record an exception thrown after the claim. Before the client call it
     * is a plain failure; once the call has started the document may have
     * reached IRD, so it is marked SEND_UNCERTAIN (never auto-requeued) and
     * counted as an attempt. Never throws.
     */
    private function recordUnexpected(int $logId, string $token, Throwable $exception, bool $sendStarted, ?CbmsCredentials $credentials): void
    {
        $detail = $this->scrub(class_basename($exception).': '.$exception->getMessage(), $credentials);

        $message = $sendStarted
            ? self::SEND_UNCERTAIN_MARKER.': the request to IRD was started but did not finish cleanly; check the IRD portal before retrying. '.$detail
            : self::UNEXPECTED_ERROR_MARKER.'; nothing was sent to IRD. '.$detail;

        $values = [
            'status' => CbmsInvoiceLog::STATUS_FAILED,
            'error_message' => $this->clip($message),
            'claim_token' => null,
            'claimed_at' => null,
        ];

        try {
            $query = CbmsInvoiceLog::query()
                ->whereKey($logId)
                ->where('status', CbmsInvoiceLog::STATUS_SYNCING)
                ->where('claim_token', $token);

            $sendStarted ? $query->increment('attempts', 1, $values) : $query->update($values);
        } catch (Throwable $writeFailure) {
            /* The row stays 'syncing'; recoverStaleClaims() fails it later. */
            $this->safeReport($writeFailure);
        }

        // After the state write, so an unwritable log channel can never leave
        // the row stuck in 'syncing' or let an exception escape.
        $this->safeReport($this->leaksSecret($exception, $credentials)
            ? new RuntimeException("CBMS send of log {$logId} failed: {$detail}")
            : $exception);
    }

    private function safeReport(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // Reporting is best-effort.
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function saleSnapshot(Sale $sale, array $payload, CompanySetting $settings): array
    {
        $invoiceNumber = trim((string) $sale->invoice_number);

        $problem = $this->sellerPanProblem($settings)
            ?? $this->numberProblem($invoiceNumber, 'Invoice number')
            ?? $this->buyerPanProblem($payload['buyer_pan']);

        return [$this->sharedSnapshot($payload, $settings) + [
            'invoice_number' => mb_substr($invoiceNumber, 0, CbmsInvoiceService::MAX_NUMBER_LENGTH),
            'invoice_date_bs' => (string) $payload['invoice_date'],
        ], $problem];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function returnSnapshot(SalesReturn $return, array $payload, CompanySetting $settings): array
    {
        $creditNoteNumber = trim((string) $return->credit_note_number);
        $isUnlinked = (bool) $return->is_unlinked || $return->sale_id === null;
        $reference = $payload['ref_invoice_number'];

        $problem = $this->sellerPanProblem($settings)
            ?? ($isUnlinked ? 'Unlinked return cannot reference an invoice; it cannot be reported to IRD as a credit note.' : null)
            ?? ($reference === null ? 'The original sale of this return is missing or has no invoice number.' : null)
            ?? $this->numberProblem((string) $reference, 'Reference invoice number')
            ?? $this->numberProblem($creditNoteNumber, 'Credit note number')
            ?? $this->buyerPanProblem($payload['buyer_pan']);

        return [$this->sharedSnapshot($payload, $settings) + [
            'invoice_number' => mb_substr($creditNoteNumber, 0, CbmsInvoiceService::MAX_NUMBER_LENGTH),
            'invoice_date_bs' => (string) $payload['credit_note_date'],
            'ref_invoice_number' => $reference === null ? null : mb_substr((string) $reference, 0, CbmsInvoiceService::MAX_NUMBER_LENGTH),
            'credit_note_number' => mb_substr($creditNoteNumber, 0, CbmsInvoiceService::MAX_NUMBER_LENGTH),
            'credit_note_date_bs' => (string) $payload['credit_note_date'],
            'reason_for_return' => $this->nullableText($payload['reason_for_return'], CbmsInvoiceService::MAX_TEXT_LENGTH),
        ], $problem];
    }

    /**
     * Same columns CbmsInvoiceService::snapshot() writes at queue time.
     * Amounts are the builder's exact decimal strings, written as-is.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sharedSnapshot(array $payload, CompanySetting $settings): array
    {
        return [
            'seller_pan' => $this->sellerPan($settings),
            'fiscal_year_bs' => (string) $payload['fiscal_year'],
            'buyer_name' => $this->nullableText($payload['buyer_name'], CbmsInvoiceService::MAX_TEXT_LENGTH),
            'buyer_pan' => $this->nullableText($payload['buyer_pan'], CbmsInvoiceService::MAX_PAN_LENGTH),
            'total_sales' => $payload['total_sales'],
            'taxable_sales_vat' => $payload['taxable_sales_vat'],
            'vat' => $payload['vat'],
            'tax_exempted_sales' => $payload['tax_exempted_sales'],
            'export_sales' => $payload['export_sales'],
        ];
    }

    private function sellerPan(CompanySetting $settings): ?string
    {
        return $this->nullableText($settings->pan_vat_number, CbmsInvoiceService::MAX_PAN_LENGTH);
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

        if (mb_strlen($number) > CbmsInvoiceService::MAX_NUMBER_LENGTH) {
            return "{$label} is longer than ".CbmsInvoiceService::MAX_NUMBER_LENGTH.' characters; the document cannot be reported to IRD.';
        }

        return null;
    }

    private function buyerPanProblem(mixed $buyerPan): ?string
    {
        return mb_strlen(trim((string) $buyerPan)) > CbmsInvoiceService::MAX_PAN_LENGTH
            ? 'Buyer PAN is longer than '.CbmsInvoiceService::MAX_PAN_LENGTH.' characters; check the customer record.'
            : null;
    }

    private function nullableText(mixed $value, int $maxLength): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    /**
     * Valid UTF-8 with the password replaced, safe to store in a text column.
     */
    private function scrub(string $text, ?CbmsCredentials $credentials): string
    {
        $password = $credentials?->password() ?? '';

        if ($password !== '') {
            $text = str_replace($password, '[redacted]', $text);
        }

        return mb_scrub($text, 'UTF-8');
    }

    private function excerpt(string $rawBody, CbmsCredentials $credentials): string
    {
        $body = trim($this->scrub($rawBody, $credentials));

        return $body === '' ? '' : 'Response: '.mb_substr($body, 0, self::MAX_EXCERPT_LENGTH);
    }

    private function clip(string $message): string
    {
        return mb_substr(trim($message), 0, self::MAX_MESSAGE_LENGTH);
    }

    /**
     * Whether the exception chain mentions the password, in which case a
     * scrubbed stand-in is reported instead of the original.
     */
    private function leaksSecret(Throwable $exception, ?CbmsCredentials $credentials): bool
    {
        $password = $credentials?->password() ?? '';

        if ($password === '') {
            return false;
        }

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (str_contains($current->getMessage(), $password)) {
                return true;
            }
        }

        return false;
    }
}
