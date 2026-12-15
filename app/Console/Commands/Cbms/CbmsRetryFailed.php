<?php

namespace App\Console\Commands\Cbms;

use App\Support\Cbms\CbmsSendService;

/**
 * Puts retryable CBMS failures back in the queue, then sends. Stale claims
 * are failed first and are never auto-resent (the lost attempt may have
 * reached IRD). Failures IRD answered with a final rejection stay failed
 * until a person retries them.
 */
class CbmsRetryFailed extends CbmsTenantCommand
{
    /**
     * @var string
     */
    protected $signature = 'cbms:retry-failed {--limit=100 : Maximum logs to send per tenant} {--tenant= : Run for one tenant id only}';

    /**
     * @var string
     */
    protected $description = 'Requeue retryable CBMS failures and send them';

    private int $limit = 100;

    protected function validateInput(): bool
    {
        $limit = $this->positiveIntOption('limit');

        if ($limit === null) {
            return false;
        }

        $this->limit = $limit;

        return true;
    }

    protected function runForTenant(): array
    {
        return $this->recoverAndRequeue() + app(CbmsSendService::class)->sendPending($this->limit);
    }
}
