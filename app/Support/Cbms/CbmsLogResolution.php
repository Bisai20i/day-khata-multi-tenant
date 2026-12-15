<?php

declare(strict_types=1);

namespace App\Support\Cbms;

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\SalesReturn;
use App\Support\Billing\MasterBillSync;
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
 * real IRD success.
 */
class CbmsLogResolution
{
    /**
     * error_message prefix of a row marked sent by a person. No '%' or '_':
     * usable as a LIKE prefix, like CbmsSendService's markers.
     */
    public const MANUAL_SENT_MARKER = 'Marked as sent';

    private const MAX_MESSAGE_LENGTH = 1000;

    /**
     * Mark one 'failed' or 'needs_review' log as sent. Returns the fresh row.
     *
     * For a bill, the credit notes of the same sale whose logs are 'pending'
     * were waiting for this bill; their send jobs are dispatched after the
     * surrounding transaction (if any) commits. A dispatch failure is
     * report()ed and never fails the mark.
     *
     * @throws DomainException when the row is missing or no longer 'failed'
     *                         or 'needs_review' (its status changed meanwhile).
     */
    public function markSent(int $logId, string $note, string $by): CbmsInvoiceLog
    {
        $message = mb_substr(
            mb_scrub(self::MANUAL_SENT_MARKER." by {$by} after checking the IRD portal: ".trim($note), 'UTF-8'),
            0,
            self::MAX_MESSAGE_LENGTH,
        );

        $affected = CbmsInvoiceLog::query()
            ->whereKey($logId)
            ->whereIn('status', [CbmsInvoiceLog::STATUS_FAILED, CbmsInvoiceLog::STATUS_NEEDS_REVIEW])
            ->update([
                'status' => CbmsInvoiceLog::STATUS_SENT,
                'sent_at' => now(),
                'error_message' => $message,
                'claim_token' => null,
                'claimed_at' => null,
            ]);

        $log = CbmsInvoiceLog::query()->find($logId);

        if ($log === null) {
            throw new DomainException('This CBMS log no longer exists.');
        }

        if ($affected === 0) {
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
