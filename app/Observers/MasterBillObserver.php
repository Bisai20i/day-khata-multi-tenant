<?php

namespace App\Observers;

use App\Models\CbmsInvoiceLog;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Support\Billing\MasterBillSync;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps `master_bills` (stored Schedule 5, T-N2/T-N3) current from the four
 * models that feed it: Sale, SalesReturn, PrintLog and CbmsInvoiceLog.
 *
 * Only `saved` is handled: Eloquent fires it after both an insert and an
 * update (even an update with nothing dirty), inside the caller's
 * transaction, so a sync failure rolls the posting back. Each sync rebuilds
 * the row from the stored state, so reacting to every save is safe and the
 * last save of a document leaves the right row.
 *
 * Timing: Sale::issue() saves the sale row BEFORE its lines (and an edit
 * deletes the old lines before updating the row), so the save event alone
 * misses the line discounts. issue() must call
 * app(MasterBillSync::class)->syncSale($sale) after persistLines(). Every
 * other header value is final when the row is saved.
 */
class MasterBillObserver
{
    public function __construct(private readonly MasterBillSync $sync) {}

    public function saved(Model $model): void
    {
        match (true) {
            $model instanceof Sale => $this->sync->syncSale($model),
            $model instanceof SalesReturn => $this->sync->syncReturn($model),
            $model instanceof PrintLog => $this->refreshPrint($model),
            $model instanceof CbmsInvoiceLog => $this->sync->refreshSync($model),
            default => null,
        };
    }

    /**
     * Print logs are written for many document types; only sales invoices
     * and credit notes are on Schedule 5. The document is read outside the
     * branch scope so the row is refreshed whoever printed it.
     */
    private function refreshPrint(PrintLog $log): void
    {
        $document = match ($log->printable_type) {
            (new Sale)->getMorphClass() => Sale::withoutGlobalScopes()->find($log->printable_id),
            (new SalesReturn)->getMorphClass() => SalesReturn::withoutGlobalScopes()->find($log->printable_id),
            default => null,
        };

        if ($document !== null) {
            $this->sync->refreshPrint($document);
        }
    }
}
