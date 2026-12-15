<?php

namespace App\Console\Commands\Cbms;

use App\Support\Cbms\CbmsSendService;

/**
 * Nightly full CBMS pass per tenant, in this order: queue recent posted
 * documents that missed their log (last 2 days), fail stale claims, requeue
 * retryable failures, then send up to 500 pending logs.
 */
class CbmsSyncNightly extends CbmsTenantCommand
{
    private const QUEUE_SINCE_DAYS = 2;

    private const SEND_LIMIT = 500;

    /**
     * @var string
     */
    protected $signature = 'cbms:sync-nightly {--tenant= : Run for one tenant id only}';

    /**
     * @var string
     */
    protected $description = 'Nightly CBMS pass: queue missed, requeue failures, send';

    protected function runForTenant(): array
    {
        $queued = $this->queueMissing(self::QUEUE_SINCE_DAYS);
        $requeued = $this->recoverAndRequeue();

        return $queued + $requeued + app(CbmsSendService::class)->sendPending(self::SEND_LIMIT);
    }
}
