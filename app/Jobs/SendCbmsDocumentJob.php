<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\Cbms\CbmsSendService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

/**
 * Sends one cbms_invoice_logs row to IRD CBMS, outside the request that
 * issued the document. Dispatched by App\Support\Cbms\CbmsDispatcher after
 * the posting transaction commits.
 *
 * Tenant context. config/queue.php marks every queue connection `central`,
 * so stancl's QueueTenancyBootstrapper adds no tenant_id to the payload and
 * the worker runs this job in central context. The job carries the tenant
 * id and wraps the send in $tenant->run(). Tenant::run() restores nothing
 * when its callback throws, so the previous context (none in a worker) is
 * restored here by hand. On the sync driver stancl has already ended tenancy
 * before handle() runs; CbmsDispatcher puts the request's tenant back.
 *
 * Retry policy belongs to CbmsSendService, not the queue: $tries = 1, and a
 * job that finds another worker already sending the same log is dropped
 * rather than released (a released job would only fail on its second pick
 * up with $tries = 1, and the claim in sendLog() already refuses a log that
 * is not 'pending'). Failed and stale sends are picked up by the scheduled
 * cbms:* commands. A job killed by its timeout leaves the log 'syncing'; the
 * stale-claim recovery moves it to 'failed' and it is never auto-resent,
 * because the lost attempt may have reached IRD.
 *
 * The payload holds two ids only: no CBMS credentials ever enter the queue.
 */
class SendCbmsDocumentJob implements ShouldQueue
{
    use Queueable;

    /**
     * Seconds the job may run beyond the HTTP client's own timeout.
     */
    private const TIMEOUT_MARGIN_SECONDS = 15;

    /**
     * One attempt: CbmsSendService owns retries.
     */
    public int $tries = 1;

    /**
     * A timed-out run is marked failed instead of being retried.
     */
    public bool $failOnTimeout = true;

    /**
     * Set in the constructor from services.cbms.timeout.
     */
    public int $timeout;

    public function __construct(public int $logId, public string $tenantId)
    {
        $this->timeout = (int) config('services.cbms.timeout', 30) + self::TIMEOUT_MARGIN_SECONDS;
    }

    /**
     * Log ids restart in every tenant database, so the overlap key carries
     * the tenant id too. The lock expires shortly after the job's own
     * timeout, so a worker killed mid-send cannot hold it forever.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("{$this->tenantId}:{$this->logId}"))
                ->dontRelease()
                ->expireAfter($this->timeout + self::TIMEOUT_MARGIN_SECONDS),
        ];
    }

    public function handle(CbmsSendService $service): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        // A deleted tenant has no log left to send.
        if ($tenant === null) {
            return;
        }

        $previousTenant = tenant();

        try {
            $tenant->run(fn () => $service->sendLog($this->logId));
        } catch (Throwable $e) {
            if ($previousTenant !== null) {
                tenancy()->initialize($previousTenant);
            } else {
                tenancy()->end();
            }

            throw $e;
        }
    }

    /**
     * The worker already reports the exception itself; this adds which
     * document failed. Only ids and the exception class are reported:
     * neither the message nor the previous exception, so nothing from the
     * request body or connection details can surface here.
     */
    public function failed(?Throwable $exception): void
    {
        report(new RuntimeException(sprintf(
            'CBMS send job failed for tenant %s, cbms_invoice_logs #%d (%s). The log is picked up by the scheduled cbms:* commands.',
            $this->tenantId,
            $this->logId,
            $exception !== null ? $exception::class : 'unknown error',
        )));
    }
}
