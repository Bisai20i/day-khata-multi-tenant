<?php

declare(strict_types=1);

namespace App\Support\Cbms;

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Billing\MasterBillSync;
use App\Support\Branches\BranchContext;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Person-triggered resolutions of a stuck cbms_invoice_logs row that are not
 * a send: today only "mark as sent", used by a platform admin who checked the
 * IRD portal and found that IRD already holds the document (e.g. a send whose
 * answer was lost, so the row ended 'failed' or 'needs_review').
 *
 * Must run inside the tenant's context (Tenant::run()): every query here
 * targets the tenant database.
 *
 * Like CbmsSendService, every status write is ONE conditional UPDATE, never
 * read-then-write (SQLite tests cannot prove lockForUpdate()). Only 'failed'
 * and 'needs_review' rows can be marked: a 'syncing' row may be mid-send, a
 * 'pending' row has not been tried, 'sent' needs nothing and 'skipped' is a
 * cancelled document.
 *
 * The send record (last_response_code, response_body, request_payload,
 * attempts) is left untouched so the last real IRD answer stays visible; the
 * error_message carries who marked it and why, starting with
 * MANUAL_SENT_MARKER so a manual resolution is always distinguishable from a
 * real IRD success. Rows that were never offered to IRD, and credit notes
 * whose bill is not 'sent', are refused (see markSent()).
 */
class CbmsLogResolution
{
    /**
     * error_message prefix of a row marked sent by a person. No '%' or '_':
     * usable as a LIKE prefix, like CbmsSendService's markers.
     */
    public const MANUAL_SENT_MARKER = 'Marked as sent';

    private const MAX_MESSAGE_LENGTH = 1000;

    private const MARKABLE_STATUSES = [
        CbmsInvoiceLog::STATUS_FAILED,
        CbmsInvoiceLog::STATUS_NEEDS_REVIEW,
    ];

    /**
     * Mark one 'failed' or 'needs_review' log as sent. Returns the fresh row.
     *
     * For a bill, the credit notes of the same sale whose logs are 'pending'
     * were waiting for this bill; their send jobs are dispatched after the
     * surrounding transaction (if any) commits. A dispatch failure is
     * report()ed and never fails the mark.
     *
     * The sale or sales return the log is for must still be 'posted': a
     * cancelled (or deleted) document is refused, because asserting IRD holds
     * a document the tenant has since cancelled would put an inactive bill
     * into Schedule 5 as synced. The document is read under its row lock in
     * the same transaction as the conditional UPDATE, so a concurrent
     * Sale::cancel()/SalesReturn::cancel() (which lock the same row) either
     * finishes first and is seen here, or waits until the mark commits.
     *
     * The row must have been offered to IRD at least once (see
     * wasOfferedToIrd()): a row that failed before any send (credentials
     * missing, seller PAN missing, unlinked return, unbuildable date) cannot
     * be held by IRD, so marking it sent would be a false claim. A credit
     * note additionally needs its original bill's log to be 'sent' - IRD
     * cannot hold a credit note against a bill it does not hold. 'sent' is
     * final (never claimable), so that read cannot go stale.
     *
     * $recordAudit, when given, is called with the row (as read before the
     * mark) inside the same transaction, right after the conditional UPDATE
     * succeeded. If it throws, the mark is rolled back and the exception
     * propagates, so a mark is never left without its audit row.
     *
     * @param  (Closure(CbmsInvoiceLog): void)|null  $recordAudit
     *
     * @throws DomainException when the row is missing, no longer 'failed'
     *                         or 'needs_review' (its status changed meanwhile),
     *                         was never offered to IRD, is a credit note whose
     *                         bill is not 'sent', or its document is no longer
     *                         posted.
     */
    public function markSent(int $logId, string $note, string $by, ?Closure $recordAudit = null): CbmsInvoiceLog
    {
        $message = mb_substr(
            mb_scrub(self::MANUAL_SENT_MARKER." by {$by} after checking the IRD portal: ".trim($note), 'UTF-8'),
            0,
            self::MAX_MESSAGE_LENGTH,
        );

        $affected = DB::transaction(function () use ($logId, $message, $recordAudit): int {
            // Not locked: the document row is the lock taken here (same order
            // as Sale::cancel()/amend(), so no lock-order deadlock), and the
            // conditional UPDATE below is the real guard on the log row.
            $current = CbmsInvoiceLog::query()->find($logId);

            if ($current === null || ! in_array($current->status, self::MARKABLE_STATUSES, true)) {
                return 0;
            }

            $document = $this->assertDocumentStillPosted($current);
            $this->assertOfferedToIrd($current);

            if ($document instanceof SalesReturn) {
                $this->assertOriginalBillSent($document);
            }

            // The status and "offered to IRD" conditions are repeated in the
            // UPDATE itself, so a concurrent claim/finalize between the read
            // above and this write can never slip a never-sent row through.
            $affected = CbmsInvoiceLog::query()
                ->whereKey($logId)
                ->whereIn('status', self::MARKABLE_STATUSES)
                ->where(fn (Builder $query) => $query
                    ->where('attempts', '>', 0)
                    ->orWhereNotNull('last_response_code')
                    ->orWhereNotNull('response_body')
                    ->orWhere('error_message', 'like', CbmsSendService::STALE_CLAIM_MARKER.'%'))
                ->update([
                    'status' => CbmsInvoiceLog::STATUS_SENT,
                    'sent_at' => now(),
                    'error_message' => $message,
                    'claim_token' => null,
                    'claimed_at' => null,
                ]);

            if ($affected > 0 && $recordAudit !== null) {
                $recordAudit($current);
            }

            return $affected;
        });

        $log = CbmsInvoiceLog::query()->find($logId);

        if ($log === null) {
            throw new DomainException('This CBMS log no longer exists.');
        }

        if ($affected === 0) {
            if (in_array($log->status, self::MARKABLE_STATUSES, true)) {
                // Still markable, so the UPDATE's "offered to IRD" condition
                // failed after a concurrent change: report it as such.
                $this->assertOfferedToIrd($log);
            }

            throw new DomainException(
                "This CBMS log is now '{$log->status}', so it can no longer be marked as sent. Reload the page and check it again.",
            );
        }

        $this->refreshMasterBill($log);

        if ($log->document_type === CbmsInvoiceLog::DOCUMENT_BILL && $log->sale_id !== null) {
            $this->dispatchWaitingReturns($log->sale_id);
        }

        return $log;
    }

    /**
     * Locks and re-reads the log's sale or sales return (outside any branch
     * scope: the platform admin has no tenant user) and refuses unless it
     * still exists and is 'posted' - the same test CbmsSendService applies
     * before a real send. Call inside a transaction.
     *
     * @throws DomainException
     */
    private function assertDocumentStillPosted(CbmsInvoiceLog $log): Sale|SalesReturn
    {
        $isReturn = $log->document_type === CbmsInvoiceLog::DOCUMENT_BILL_RETURN;
        $id = $isReturn ? $log->sales_return_id : $log->sale_id;
        $label = $isReturn ? 'sales return (credit note)' : 'sale';

        $document = $id === null ? null : BranchContext::unrestricted(
            fn (): Sale|SalesReturn|null => ($isReturn ? SalesReturn::query() : Sale::query())->lockForUpdate()->find($id),
        );

        if ($document === null) {
            throw new DomainException("The {$label} for this CBMS log no longer exists, so it cannot be marked as sent.");
        }

        if ($document->status !== 'posted') {
            throw new DomainException("The {$label} for this CBMS log is no longer posted (status: {$document->status}), so it cannot be marked as sent.");
        }

        return $document;
    }

    /**
     * Whether the row was ever handed to IRD: an attempt was counted, IRD
     * answered (code or body), or a claim expired mid-send (STALE_CLAIM_MARKER
     * leaves attempts at 0 although the lost request may have reached IRD -
     * exactly the case mark-sent exists for). A row with none of these failed
     * before any send (credentials or seller PAN missing, unlinked return,
     * unbuildable payload), so IRD cannot hold it. Mirrored as SQL in
     * markSent()'s UPDATE; keep the two in step.
     */
    private function wasOfferedToIrd(CbmsInvoiceLog $log): bool
    {
        return (int) $log->attempts > 0
            || $log->last_response_code !== null
            || $log->response_body !== null
            || str_starts_with((string) $log->error_message, CbmsSendService::STALE_CLAIM_MARKER);
    }

    /**
     * @throws DomainException
     */
    private function assertOfferedToIrd(CbmsInvoiceLog $log): void
    {
        if ($this->wasOfferedToIrd($log)) {
            return;
        }

        throw new DomainException(
            'This CBMS log was never sent to IRD (no attempt and no IRD response is recorded), so IRD cannot hold this document. '
            .'Fix the cause shown in its error message and use Retry instead of marking it as sent.',
        );
    }

    /**
     * A credit note can only be held by IRD if its original bill is, so the
     * bill's log (sales_returns.sale_id -> cbms_invoice_logs.sale_id, the
     * same link CbmsSendService checks before it sends a credit note) must
     * already be 'sent'.
     *
     * @throws DomainException
     */
    private function assertOriginalBillSent(SalesReturn $return): void
    {
        $billStatus = $return->sale_id === null ? null : CbmsInvoiceLog::query()
            ->where('document_type', CbmsInvoiceLog::DOCUMENT_BILL)
            ->where('sale_id', $return->sale_id)
            ->value('status');

        if ($billStatus === CbmsInvoiceLog::STATUS_SENT) {
            return;
        }

        $state = is_string($billStatus) ? "its CBMS log is '{$billStatus}'" : 'it has no CBMS log';

        throw new DomainException(
            "The original bill of this credit note is not recorded as sent to IRD ({$state}), so the credit note cannot be marked as sent. Resolve the bill first.",
        );
    }

    /**
     * Pending credit-note logs whose original bill is the given sale. A
     * billreturn log carries only sales_return_id; the link to the bill is
     * sales_returns.sale_id (the same link CbmsSendService checks before it
     * sends a credit note). Read without global scopes: the platform admin
     * has no tenant user, so no branch scope may filter these.
     */
    public function waitingReturnCount(int $saleId): int
    {
        return $this->waitingReturnsQuery($saleId)->count();
    }

    /**
     * The query-builder update above fires no model event, so
     * MasterBillObserver never sees it: refresh the Schedule 5 "Sync with IRD"
     * columns by hand. Best-effort - it must never undo the mark.
     */
    private function refreshMasterBill(CbmsInvoiceLog $log): void
    {
        try {
            app(MasterBillSync::class)->refreshSync($log);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Same approach as CbmsDispatcher::dispatchWhenPending(): dispatch after
     * commit, never let a dispatch failure escape, and put the tenant back
     * afterwards - on the sync driver the job runs inline and stancl's queue
     * bootstrapper ends tenancy for a payload without a tenant_id.
     */
    private function dispatchWaitingReturns(int $saleId): void
    {
        $tenant = tenant();
        $tenantId = $tenant?->getTenantKey();

        if ($tenantId === null) {
            return;
        }

        try {
            $logIds = $this->waitingReturnsQuery($saleId)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        } catch (Throwable $e) {
            report($e);

            return;
        }

        if ($logIds === []) {
            return;
        }

        try {
            DB::afterCommit(function () use ($logIds, $tenant, $tenantId): void {
                try {
                    if ($this->dispatchReachesWorkers()) {
                        foreach ($logIds as $logId) {
                            SendCbmsDocumentJob::dispatch($logId, (string) $tenantId);
                        }
                    }
                } catch (Throwable $e) {
                    report($e);
                } finally {
                    if (! tenancy()->initialized || tenant()?->getTenantKey() !== $tenantId) {
                        tenancy()->initialize($tenant);
                    }
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return Builder<CbmsInvoiceLog>
     */
    private function waitingReturnsQuery(int $saleId): Builder
    {
        return CbmsInvoiceLog::query()
            ->where('document_type', CbmsInvoiceLog::DOCUMENT_BILL_RETURN)
            ->where('status', CbmsInvoiceLog::STATUS_PENDING)
            ->whereIn(
                'sales_return_id',
                SalesReturn::query()->withoutGlobalScopes()->select('id')->where('sale_id', $saleId)->toBase(),
            );
    }

    /**
     * Copy of CbmsDispatcher::dispatchReachesWorkers() (private there): false
     * when the job row would land in the tenant database, where no worker
     * reads. The pending logs are then sent by the scheduled
     * `cbms:send-pending` run instead.
     */
    private function dispatchReachesWorkers(): bool
    {
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");

        if ($driver !== 'database') {
            return true;
        }

        $dbConnection = config("queue.connections.{$connection}.connection");

        return ($dbConnection !== null && $dbConnection !== '') || ! tenancy()->initialized;
    }
}
