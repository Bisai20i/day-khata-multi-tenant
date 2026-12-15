<?php

namespace App\Support\Cbms;

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one-line hooks Sale and SalesReturn call when a document is issued,
 * so CBMS reporting never decides whether a sale or return is saved.
 *
 * Each hook runs inside the document's posting transaction and does two
 * things:
 *
 *  1. Creates (or finds) the frozen cbms_invoice_logs row through
 *     CbmsInvoiceService. Creating it in the same transaction means a
 *     rolled-back sale leaves no log, and a committed sale always has one.
 *     Any failure is report()ed and swallowed: the sale wins, and the
 *     scheduled `cbms:queue-pending` command creates the missing log later.
 *     The only exceptions rethrown are a deadlock or a lost connection: on
 *     MySQL those have already rolled back the whole posting transaction,
 *     so swallowing them would let the rest of the posting run outside any
 *     transaction. Rethrowing them fails the request with nothing saved.
 *  2. When the log is 'pending', registers an after-commit callback that
 *     dispatches SendCbmsDocumentJob. The HTTP call to IRD therefore never
 *     runs inside the request's transaction, never runs for a rolled-back
 *     sale, and a dispatch failure (or, on the sync driver, a send failure)
 *     is report()ed instead of reaching the user after the sale committed.
 *
 * Queue placement. config/queue.php marks every connection `central`, so
 * stancl's QueueTenancyBootstrapper never adds a tenant_id to the payload;
 * the job therefore carries the tenant id itself. config/queue.php pins the
 * `database` queue to the central DB connection, so a job dispatched inside
 * tenant context still reaches the workers. dispatchReachesWorkers() remains
 * as a guard for a set-up that leaves that connection unset: the job is then
 * not dispatched, the log stays 'pending' and `cbms:send-pending` sends it on
 * its next scheduled run.
 *
 * Nothing here talks to IRD and nothing here is static, so tests can swap
 * the dispatcher or the job freely (Queue::fake()).
 */
class CbmsDispatcher
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    public function __construct(private readonly CbmsInvoiceService $invoices) {}

    /**
     * A new bill was posted (Sale::issue()).
     */
    public function invoiceIssued(Sale $sale): void
    {
        $this->dispatchWhenPending($this->guarded(fn (): ?CbmsInvoiceLog => $this->invoices->queueInvoice($sale)));
    }

    /**
     * A bill was amended in place (Sale::amend()). It keeps its row and
     * number, so its log stays the same row: a 'pending' log is sent with
     * the amended figures because CbmsSendService rebuilds the payload from
     * the live sale at claim time. A 'sent' log is left alone (an edit of a
     * sent bill is blocked by the IRD lock; the correction flow issues a new
     * bill instead). A 'failed' or 'needs_review' log also re-snapshots on
     * its retry. A bill issued before CBMS was switched on gets its log now.
     */
    public function invoiceAmended(Sale $sale): void
    {
        $this->dispatchWhenPending($this->guarded(fn (): ?CbmsInvoiceLog => $this->invoices->queueInvoice($sale)));
    }

    /**
     * A sales return (credit note) reached status 'posted': SalesReturn::
     * post(), postUnlinked() or approve(). A credit note whose bill is not
     * yet sent stays 'pending' after the send attempt; the hourly run sends
     * it once the bill is through.
     */
    public function returnPosted(SalesReturn $return): void
    {
        $this->dispatchWhenPending($this->guarded(fn (): ?CbmsInvoiceLog => $this->invoices->queueBillReturn($return)));
    }

    /**
     * Run a queueing call so it can never fail the posting it belongs to.
     *
     * @param  callable(): ?CbmsInvoiceLog  $queue
     */
    private function guarded(callable $queue): ?CbmsInvoiceLog
    {
        try {
            return $queue();
        } catch (Throwable $e) {
            if ($this->causedByConcurrencyError($e) || $this->causedByLostConnection($e)) {
                throw $e;
            }

            report($e);

            return null;
        }
    }

    /**
     * Dispatch the send job after the surrounding transaction commits. A
     * null log (CBMS off, document not issued) or any status other than
     * 'pending' dispatches nothing.
     */
    private function dispatchWhenPending(?CbmsInvoiceLog $log): void
    {
        if ($log === null || $log->status !== CbmsInvoiceLog::STATUS_PENDING) {
            return;
        }

        $tenant = tenant();
        $tenantId = $tenant?->getTenantKey();

        if ($tenantId === null) {
            return;
        }

        $logId = (int) $log->getKey();

        try {
            DB::afterCommit(function () use ($logId, $tenant, $tenantId): void {
                try {
                    if ($this->dispatchReachesWorkers()) {
                        SendCbmsDocumentJob::dispatch($logId, (string) $tenantId);
                    }
                } catch (Throwable $e) {
                    report($e);
                } finally {
                    // On the sync driver the job runs inline, and stancl's
                    // queue bootstrapper ends tenancy for a payload without a
                    // tenant_id (every connection here is `central`). Put the
                    // request's tenant back so the rest of the request - other
                    // after-commit callbacks, logging, the response - still
                    // runs against the tenant database.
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
     * False when the job row would be written to the tenant database, where
     * no queue worker reads: the default queue connection uses the database
     * driver with no explicit DB connection while tenancy is initialized
     * (the default DB connection is then the tenant one). The pending log is
     * then left for the scheduled `cbms:send-pending` run instead of piling
     * up dead rows in the tenant's jobs table.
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
