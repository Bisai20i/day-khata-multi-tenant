<?php

namespace App\Console\Commands\Cbms;

/**
 * Safety net for the post-commit CBMS queue hooks: queues posted sales and
 * sales returns from the last few days that have no cbms_invoice_logs row.
 * Never looks further back than --since days.
 */
class CbmsQueuePending extends CbmsTenantCommand
{
    /**
     * @var string
     */
    protected $signature = 'cbms:queue-pending {--since=2 : Only documents from the last N days} {--tenant= : Run for one tenant id only}';

    /**
     * @var string
     */
    protected $description = 'Queue recent posted sales and returns that have no CBMS log';

    private int $sinceDays = 2;

    protected function validateInput(): bool
    {
        $since = $this->positiveIntOption('since');

        if ($since === null) {
            return false;
        }

        $this->sinceDays = $since;

        return true;
    }

    protected function runForTenant(): array
    {
        return $this->queueMissing($this->sinceDays);
    }
}
