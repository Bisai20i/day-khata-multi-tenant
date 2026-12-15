<?php

namespace App\Console\Commands\Cbms;

use App\Models\CbmsInvoiceLog;
use App\Support\Cbms\CbmsSendService;

/**
 * Sends the pending CBMS logs (oldest first, bills before credit notes).
 * Intended to run hourly.
 */
class CbmsSendPending extends CbmsTenantCommand
{
    /**
     * @var string
     */
    protected $signature = 'cbms:send-pending {--limit=100 : Maximum logs to send per tenant} {--type= : Only "bill" or "billreturn"} {--tenant= : Run for one tenant id only}';

    /**
     * @var string
     */
    protected $description = 'Send pending invoices and credit notes to IRD CBMS';

    private int $limit = 100;

    private ?string $documentType = null;

    protected function validateInput(): bool
    {
        $limit = $this->positiveIntOption('limit');

        if ($limit === null) {
            return false;
        }

        $this->limit = $limit;
        $type = $this->option('type');

        if (is_string($type) && $type !== '') {
            if (! in_array($type, [CbmsInvoiceLog::DOCUMENT_BILL, CbmsInvoiceLog::DOCUMENT_BILL_RETURN], true)) {
                $this->error('--type must be "bill" or "billreturn".');

                return false;
            }

            $this->documentType = $type;
        }

        return true;
    }

    protected function runForTenant(): array
    {
        return app(CbmsSendService::class)->sendPending($this->limit, $this->documentType);
    }
}
