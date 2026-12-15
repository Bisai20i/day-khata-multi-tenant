<?php

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\MasterBill;
use App\Models\Sale;
use App\Models\Tenant;
use App\Support\Cbms\CbmsClientContract;
use App\Support\Cbms\CbmsResult;
use App\Support\Cbms\CbmsSendService;
use App\Support\Cbms\SimulationCbmsClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\Cbms\CbmsScriptedClient;
use Tests\Feature\Tenant\Cbms\CbmsTestKit;

/**
 * CBMS queueing (CbmsInvoiceService + CbmsDispatcher), sending
 * (CbmsSendService), the IRD lock it feeds (Sale::isFinalized() /
 * isIrdLocked(), backed by the protected Sale::isSentToIrd()) and the
 * Schedule 5 sync columns it refreshes. The IRD API is always a test double
 * bound in the container; nothing reaches the network.
 *
 * SQLite cannot prove lockForUpdate(); the claim tests below cover the part
 * that does not depend on it - every transition is one conditional UPDATE, so
 * a row another worker holds is never claimed twice and a finalize whose
 * claim was lost never overwrites the row.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    CbmsTestKit::freezeTime();
});

afterEach(function () {
    tenancy()->end();
    Carbon::setTestNow();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function cbmsTSend(int $logId): CbmsInvoiceLog
{
    return app(CbmsSendService::class)->sendLog($logId);
}

function cbmsTMasterBill(Sale $sale): MasterBill
{
    return MasterBill::withoutGlobalScopes()->where('sale_id', $sale->getKey())->firstOrFail();
}

test('posting a bill queues a pending snapshot and dispatches the send job after commit', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-queue.tenant-test');

    $logId = $tenant->run(function (): int {
        $sale = CbmsTestKit::postSale();
        $log = CbmsTestKit::logFor($sale);

        expect($log)->not->toBeNull()
            ->and($log->status)->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and($log->document_type)->toBe(CbmsInvoiceLog::DOCUMENT_BILL)
            ->and($log->invoice_number)->toBe($sale->invoice_number)
            ->and($log->invoice_date_bs)->toBe(CbmsTestKit::TODAY_BS_IRD)
            ->and($log->fiscal_year_bs)->toBe(CbmsTestKit::FISCAL_YEAR_BS)
            ->and($log->seller_pan)->toBe(CbmsTestKit::SELLER_PAN)
            ->and($log->buyer_name)->toBe('Buyer One')
            ->and($log->total_sales)->toBe('1130.00')
            ->and($log->taxable_sales_vat)->toBe('1000.00')
            ->and($log->vat)->toBe('130.00')
            ->and($log->attempts)->toBe(0)
            ->and($log->error_message)->toBeNull();

        return (int) $log->id;
    });

    Queue::assertPushed(SendCbmsDocumentJob::class, fn (SendCbmsDocumentJob $job): bool => $job->logId === $logId
        && $job->tenantId === (string) $tenant->getTenantKey());
});

test('nothing is queued unless the company has both IRD mode and CBMS switched on', function (array $settings) {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-off-'.md5(json_encode($settings)).'.tenant-test', $settings);

    $tenant->run(function (): void {
        CbmsTestKit::postSale();

        expect(CbmsInvoiceLog::query()->count())->toBe(0);
    });

    Queue::assertNotPushed(SendCbmsDocumentJob::class);
})->with([
    'IRD mode off' => [['ird_mode_enabled' => false]],
    'CBMS off' => [['cbms_enabled' => false]],
    'both off' => [['ird_mode_enabled' => false, 'cbms_enabled' => false]],
]);

test('a company with no seller PAN parks the bill for review and dispatches nothing', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-no-pan.tenant-test', ['pan_vat_number' => null]);

    $tenant->run(function (): void {
        $log = CbmsTestKit::logFor(CbmsTestKit::postSale());

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($log->error_message)->toContain('Seller PAN');
    });

    Queue::assertNotPushed(SendCbmsDocumentJob::class);
});

test('a successful send marks the log sent, stores the payload without the login and refreshes Schedule 5', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient(200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-send-ok.tenant-test');

    $tenant->run(function () use ($client): void {
        $sale = CbmsTestKit::postSale();
        $log = CbmsTestKit::logFor($sale);

        expect(cbmsTMasterBill($sale)->sync_with_ird)->toBeFalse()
            ->and($sale->fresh()->isFinalized())->toBeFalse()
            ->and($sale->fresh()->isIrdLocked())->toBeFalse();

        $sent = cbmsTSend($log->id);

        expect($sent->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and($sent->attempts)->toBe(1)
            ->and($sent->last_response_code)->toBe(200)
            ->and($sent->sent_at)->not->toBeNull()
            ->and($sent->claim_token)->toBeNull()
            ->and($sent->claimed_at)->toBeNull()
            ->and($sent->error_message)->toBeNull()
            ->and($sent->request_payload)->not->toHaveKey('username')->not->toHaveKey('password')
            ->and($sent->request_payload['seller_pan'])->toBe(CbmsTestKit::SELLER_PAN)
            ->and($sent->request_payload['total_sales'])->toBe('1130.00')
            ->and($sent->getRawOriginal('request_payload'))->not->toContain(CbmsTestKit::PASSWORD);

        $wire = $client->lastPayload();

        expect($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL])
            ->and($wire['username'])->toBe(CbmsTestKit::USERNAME)
            ->and($wire['password'])->toBe(CbmsTestKit::PASSWORD)
            ->and($wire['seller_pan'])->toBe(CbmsTestKit::SELLER_PAN)
            ->and($wire['invoice_number'])->toBe($sale->invoice_number)
            ->and($wire['invoice_date'])->toBe(CbmsTestKit::TODAY_BS_IRD)
            ->and($wire['fiscal_year'])->toBe(CbmsTestKit::FISCAL_YEAR_BS)
            ->and($wire['total_sales'])->toBe('1130.00')
            ->and($wire['vat'])->toBe('130.00')
            ->and($wire['isrealtime'])->toBeTrue()
            ->and($wire['datetimeClient'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/');

        $bill = cbmsTMasterBill($sale);

        expect($bill->sync_with_ird)->toBeTrue()
            ->and($bill->synced_at)->not->toBeNull()
            ->and($bill->is_realtime)->toBeTrue()
            // Sent to IRD = finalized, so the IRD lock now applies.
            ->and($sale->fresh()->isFinalized())->toBeTrue()
            ->and($sale->fresh()->isIrdLocked())->toBeTrue();
    });
});

test('a non-realtime sync mode is reported to IRD as isrealtime false', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient(200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-nightly.tenant-test', ['cbms_sync_mode' => 'nightly']);

    $tenant->run(fn () => cbmsTSend(CbmsTestKit::logFor(CbmsTestKit::postSale())->id));

    expect($client->lastPayload()['isrealtime'])->toBeFalse();
});

test('the sent-to-IRD check reads a preloaded flag, a loaded log or the table, and only a sent log counts', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-is-sent.tenant-test');

    $tenant->run(function (): void {
        $sale = CbmsTestKit::postSale();
        $log = CbmsTestKit::logFor($sale);
        $withFlag = fn (): Sale => Sale::query()
            ->withExists(['cbmsInvoiceLog as is_sent_to_ird' => fn ($query) => $query->where('status', CbmsInvoiceLog::STATUS_SENT)])
            ->findOrFail($sale->id);

        foreach ([CbmsInvoiceLog::STATUS_FAILED, CbmsInvoiceLog::STATUS_NEEDS_REVIEW, CbmsInvoiceLog::STATUS_SYNCING] as $status) {
            CbmsTestKit::forceLog($log, ['status' => $status]);

            expect($sale->fresh()->isFinalized())->toBeFalse()
                ->and($withFlag()->isFinalized())->toBeFalse()
                ->and($sale->fresh()->load('cbmsInvoiceLog')->isFinalized())->toBeFalse();
        }

        CbmsTestKit::forceLog($log, ['status' => CbmsInvoiceLog::STATUS_SENT]);

        expect($sale->fresh()->isFinalized())->toBeTrue()
            ->and($withFlag()->isFinalized())->toBeTrue()
            ->and($sale->fresh()->load('cbmsInvoiceLog')->isFinalized())->toBeTrue();
    });
});

test('IRD answers map to failed or needs_review and only a transport failure is requeued', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    (new CbmsScriptedClient(100, 101, 104, 'unreachable'))->bind();
    $tenant = CbmsTestKit::tenant('cbms-codes.tenant-test');

    $tenant->run(function (): void {
        $logs = [];

        foreach (['bad_login', 'duplicate', 'rejected', 'unreachable'] as $case) {
            $sale = CbmsTestKit::postSale();
            $logs[$case] = cbmsTSend(CbmsTestKit::logFor($sale)->id);

            expect(cbmsTMasterBill($sale)->sync_with_ird)->toBeFalse()
                ->and($sale->fresh()->isFinalized())->toBeFalse();
        }

        expect($logs['bad_login']->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($logs['bad_login']->last_response_code)->toBe(100)
            ->and($logs['bad_login']->error_message)->toContain('IRD rejected the CBMS username, password or seller PAN')
            ->and($logs['duplicate']->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($logs['duplicate']->last_response_code)->toBe(101)
            ->and($logs['duplicate']->error_message)->toContain('already reported')
            ->and($logs['rejected']->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($logs['rejected']->last_response_code)->toBe(104)
            ->and($logs['rejected']->error_message)->toContain('IRD rejected the document (code 104)')
            ->and($logs['unreachable']->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($logs['unreachable']->last_response_code)->toBeNull()
            ->and($logs['unreachable']->error_message)->toStartWith(CbmsSendService::UNREACHABLE_MARKER);

        foreach ($logs as $log) {
            expect($log->attempts)->toBe(1)->and($log->sent_at)->toBeNull();
        }

        $service = app(CbmsSendService::class);

        expect($service->requeueRetryable())->toBe(1)
            ->and($logs['unreachable']->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and($logs['bad_login']->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($logs['duplicate']->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($logs['rejected']->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_FAILED);

        // At the attempt cap a transport failure stays failed.
        CbmsTestKit::forceLog($logs['unreachable'], ['status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => CbmsSendService::DEFAULT_MAX_ATTEMPTS]);

        expect($service->requeueRetryable())->toBe(0);
    });
});

test('a row another worker holds, or one already sent, is never claimed or sent again', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-claim.tenant-test');

    $tenant->run(function (): void {
        $held = CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), [
            'status' => CbmsInvoiceLog::STATUS_SYNCING,
            'claim_token' => 'other-worker',
            'claimed_at' => now(),
        ]);
        $sent = CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), [
            'status' => CbmsInvoiceLog::STATUS_SENT,
            'sent_at' => now(),
            'attempts' => 1,
        ]);

        $service = app(CbmsSendService::class);

        expect($service->sendLog($held->id)->claim_token)->toBe('other-worker')
            ->and($held->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_SYNCING)
            ->and($service->sendLog($sent->id)->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and($service->retryFailed($sent->id)->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and($service->retryFailed($held->id)->status)->toBe(CbmsInvoiceLog::STATUS_SYNCING)
            ->and($sent->fresh()->attempts)->toBe(1)
            ->and($service->sendLog(999999))->toBeNull();
    });

    expect($client->calls)->toBe([]);
});

test('a finalize whose claim was lost mid-send never overwrites the row', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    (new CbmsScriptedClient(function (array $payload, string $type): CbmsResult {
        // Stale-claim recovery (or a person) took the row while IRD was answering.
        CbmsInvoiceLog::query()->where('status', CbmsInvoiceLog::STATUS_SYNCING)->update([
            'status' => CbmsInvoiceLog::STATUS_FAILED,
            'claim_token' => null,
            'error_message' => CbmsSendService::STALE_CLAIM_MARKER.' after 30 minutes',
        ]);

        return CbmsResult::fromCode(200, $type);
    }))->bind();
    $tenant = CbmsTestKit::tenant('cbms-lost-claim.tenant-test');

    $tenant->run(function (): void {
        $log = cbmsTSend(CbmsTestKit::logFor(CbmsTestKit::postSale())->id);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($log->error_message)->toStartWith(CbmsSendService::STALE_CLAIM_MARKER)
            ->and($log->attempts)->toBe(0)
            ->and($log->sent_at)->toBeNull();
    });
});

test('claims older than 30 minutes become failed and are never auto-resent', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-stale.tenant-test');

    $tenant->run(function (): void {
        $stale = CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), [
            'status' => CbmsInvoiceLog::STATUS_SYNCING, 'claim_token' => 'lost', 'claimed_at' => now()->subMinutes(31), 'attempts' => 2,
        ]);
        $unclaimed = CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), [
            'status' => CbmsInvoiceLog::STATUS_SYNCING, 'claim_token' => 'odd', 'claimed_at' => null,
        ]);
        $fresh = CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), [
            'status' => CbmsInvoiceLog::STATUS_SYNCING, 'claim_token' => 'busy', 'claimed_at' => now()->subMinutes(5),
        ]);

        $service = app(CbmsSendService::class);

        expect($service->recoverStaleClaims())->toBe(2);

        $stale = $stale->fresh();

        expect($stale->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($stale->error_message)->toStartWith(CbmsSendService::STALE_CLAIM_MARKER)
            ->and($stale->claim_token)->toBeNull()
            ->and($stale->claimed_at)->not->toBeNull()
            ->and($stale->attempts)->toBe(2)
            ->and($unclaimed->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($fresh->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_SYNCING)
            ->and($fresh->fresh()->claim_token)->toBe('busy')
            ->and($service->requeueRetryable())->toBe(0);

        // The scheduled run recovers first and then sends only pending rows.
        expect($service->sendPending()['total'])->toBe(0)
            ->and($stale->fresh()->status)->toBe(CbmsInvoiceLog::STATUS_FAILED);
    });

    expect($client->calls)->toBe([]);
});

test('a credit note waits for its bill to be sent, then references it', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient(200, 200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-billreturn.tenant-test');

    $tenant->run(function () use ($client): void {
        $sale = CbmsTestKit::postSale();
        $return = CbmsTestKit::postReturn($sale);
        $billLog = CbmsTestKit::logFor($sale);
        $returnLog = CbmsTestKit::logFor($return);

        expect($returnLog->status)->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and($returnLog->document_type)->toBe(CbmsInvoiceLog::DOCUMENT_BILL_RETURN)
            ->and($returnLog->ref_invoice_number)->toBe($sale->invoice_number);

        $waiting = cbmsTSend($returnLog->id);

        expect($waiting->status)->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and($waiting->attempts)->toBe(0)
            ->and($waiting->error_message)->toContain('Waiting for the original bill')
            ->and($client->calls)->toBe([]);

        expect(cbmsTSend($billLog->id)->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and(cbmsTSend($returnLog->id)->status)->toBe(CbmsInvoiceLog::STATUS_SENT);

        $wire = $client->lastPayload();

        expect($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL, CbmsResult::DOCUMENT_BILL_RETURN])
            ->and($wire['ref_invoice_number'])->toBe($sale->invoice_number)
            ->and($wire['credit_note_number'])->toBe($return->credit_note_number)
            ->and($wire['credit_note_date'])->toBe(CbmsTestKit::TODAY_BS_IRD)
            ->and($wire['reason_for_return'])->toBe('Damaged goods')
            ->and(MasterBill::withoutGlobalScopes()->where('sales_return_id', $return->id)->value('sync_with_ird'))->toBeTruthy();
    });
});

test('the scheduled batch sends bills before credit notes so both go in one run', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient(200, 200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-batch-order.tenant-test');

    $tenant->run(function () use ($client): void {
        $sale = CbmsTestKit::postSale();
        CbmsTestKit::postReturn($sale);

        // Make the credit note the older row, so only the type ordering can put the bill first.
        CbmsInvoiceLog::query()->where('document_type', CbmsInvoiceLog::DOCUMENT_BILL_RETURN)->update(['updated_at' => now()->subHour()]);

        expect(app(CbmsSendService::class)->sendPending())->toBe([
            'sent' => 2, 'failed' => 0, 'needs_review' => 0, 'skipped' => 0, 'deferred' => 0, 'total' => 2,
        ])->and($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL, CbmsResult::DOCUMENT_BILL_RETURN]);
    });
});

test('a credit note answered 105 says the bill is missing, but a 101 gets a neutral conflict message', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    (new CbmsScriptedClient(200, 105, 200, 101))->bind();
    $tenant = CbmsTestKit::tenant('cbms-billreturn-review.tenant-test');

    $tenant->run(function (): void {
        $logs = [];

        foreach ([105, 101] as $code) {
            $sale = CbmsTestKit::postSale();
            $return = CbmsTestKit::postReturn($sale);

            expect(cbmsTSend(CbmsTestKit::logFor($sale)->id)->status)->toBe(CbmsInvoiceLog::STATUS_SENT);

            $logs[$code] = cbmsTSend(CbmsTestKit::logFor($return)->id);
        }

        expect($logs[105]->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($logs[105]->last_response_code)->toBe(105)
            ->and($logs[105]->error_message)->toStartWith('IRD cannot find the referenced bill')
            ->and($logs[105]->error_message)->toContain('(code 105)')
            ->and($logs[101]->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($logs[101]->last_response_code)->toBe(101)
            ->and($logs[101]->error_message)->toBe('IRD reported a conflict (code 101); verify on the IRD portal whether the credit note already exists before marking it as sent.')
            ->and($logs[101]->error_message)->not->toContain('cannot find');
    });
});

test('a batch stops after three unreachable sends in a row and leaves the rest pending', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    // A success in between resets the streak: the run stops on the 6th row.
    $client = (new CbmsScriptedClient('unreachable', 'unreachable', 200, 'unreachable', 'unreachable', 'unreachable', 200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-batch-unreachable.tenant-test');
    Log::spy();

    $tenant->run(function () use ($client): void {
        $ids = [];

        for ($i = 0; $i < 7; $i++) {
            $ids[] = (int) CbmsTestKit::logFor(CbmsTestKit::postSale())->id;
        }

        expect(app(CbmsSendService::class)->sendPending())->toBe([
            'sent' => 1, 'failed' => 5, 'needs_review' => 0, 'skipped' => 0, 'deferred' => 0, 'total' => 6,
        ])->and($client->calls)->toHaveCount(6);

        $untouched = CbmsInvoiceLog::query()->findOrFail($ids[6]);

        expect($untouched->status)->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and($untouched->attempts)->toBe(0);

        // Attempt counting is unchanged: each row actually sent counts one.
        foreach ([0, 1, 3, 4, 5] as $index) {
            $log = CbmsInvoiceLog::query()->findOrFail($ids[$index]);

            expect($log->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
                ->and($log->error_message)->toStartWith(CbmsSendService::UNREACHABLE_MARKER)
                ->and($log->attempts)->toBe(1);
        }
    });

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'stopping this run for the tenant')
            && $context['consecutive_unreachable'] === CbmsSendService::MAX_CONSECUTIVE_UNREACHABLE
            && $context['remaining_pending'] === 1)
        ->once();
});

test('a bill cancelled while still pending is skipped, not sent', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-cancelled.tenant-test');

    $tenant->run(function (): void {
        $sale = CbmsTestKit::postSale();
        $sale->cancel(CbmsTestKit::owner(), 'Customer changed their mind');

        $log = cbmsTSend(CbmsTestKit::logFor($sale)->id);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_SKIPPED)
            ->and($log->error_message)->toContain('cancelled')
            ->and($log->attempts)->toBe(0);
    });

    expect($client->calls)->toBe([]);
});

test('amending or cancelling a bill is refused while its send is in flight', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-in-flight.tenant-test');

    $tenant->run(function (): void {
        $sale = CbmsTestKit::postSale();
        $line = $sale->lines()->firstOrFail();
        CbmsTestKit::forceLog(CbmsTestKit::logFor($sale), [
            'status' => CbmsInvoiceLog::STATUS_SYNCING, 'claim_token' => 'in-flight', 'claimed_at' => now(),
        ]);

        expect(fn () => $sale->fresh()->amend(
            ['customer_id' => $sale->customer_id, 'invoice_type' => 'full', 'date' => CbmsTestKit::TODAY, 'payment_mode' => 'credit', 'edit_count' => 0],
            [['item_id' => $line->item_id, 'quantity' => 2, 'rate' => 1000, 'discount' => 0]],
            CbmsTestKit::owner(),
        ))->toThrow(InvalidArgumentException::class, 'being reported to the IRD right now');

        expect(fn () => $sale->fresh()->cancel(CbmsTestKit::owner(), 'Customer changed their mind'))
            ->toThrow(InvalidArgumentException::class, 'being reported to the IRD right now');

        $sale = $sale->fresh();

        expect($sale->status)->toBe('posted')
            ->and($sale->total)->toBe('1130.00');
    });
});

test('missing credentials fail the row without sending, and only that failure is requeued once they exist', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-no-credentials.tenant-test', ['cbms_password' => null]);

    $tenant->run(function (): void {
        $log = cbmsTSend(CbmsTestKit::logFor(CbmsTestKit::postSale())->id);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($log->error_message)->toStartWith(CbmsSendService::CREDENTIALS_MISSING_MARKER)
            ->and($log->attempts)->toBe(0)
            // Not a transport failure: the plain retry rule leaves it alone.
            ->and(app(CbmsSendService::class)->requeueRetryable())->toBe(0);
    });

    expect($client->calls)->toBe([]);
});

test('the CBMS password is stored encrypted, hidden from arrays and scrubbed from what IRD echoes back', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    (new CbmsScriptedClient(
        fn (): CbmsResult => CbmsResult::failed('Login failed for test@321', 500),
    ))->bind();
    $tenant = CbmsTestKit::tenant('cbms-secret.tenant-test');

    $tenant->run(function (): void {
        $raw = (string) DB::table('company_settings')->value('cbms_password');
        $settings = CompanySetting::current();

        expect($raw)->not->toBe('')
            ->and($raw)->not->toContain(CbmsTestKit::PASSWORD)
            ->and($settings->cbms_password)->toBe(CbmsTestKit::PASSWORD)
            ->and($settings->toArray())->not->toHaveKey('cbms_password')
            ->and(json_encode($settings))->not->toContain(CbmsTestKit::PASSWORD);

        $log = cbmsTSend(CbmsTestKit::logFor(CbmsTestKit::postSale())->id);
        $stored = json_encode(DB::table('cbms_invoice_logs')->where('id', $log->id)->first());

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($log->response_body)->toContain('[redacted]')
            ->and($log->error_message)->toContain('[redacted]')
            ->and($stored)->not->toContain(CbmsTestKit::PASSWORD)
            ->and($stored)->not->toContain(CbmsTestKit::USERNAME);
    });
});

test('an exception after the request started is recorded as an uncertain send, scrubbed and never auto-requeued', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    (new CbmsScriptedClient(function (): CbmsResult {
        throw new RuntimeException('socket closed while sending test@321');
    }))->bind();
    $tenant = CbmsTestKit::tenant('cbms-uncertain.tenant-test');
    Exceptions::fake();

    $tenant->run(function (): void {
        $log = cbmsTSend(CbmsTestKit::logFor(CbmsTestKit::postSale())->id);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
            ->and($log->error_message)->toStartWith(CbmsSendService::SEND_UNCERTAIN_MARKER)
            ->and($log->error_message)->not->toContain(CbmsTestKit::PASSWORD)
            ->and($log->attempts)->toBe(1)
            ->and($log->claim_token)->toBeNull()
            ->and(app(CbmsSendService::class)->requeueRetryable())->toBe(0);
    });

    Exceptions::assertReported(fn (Throwable $e): bool => str_contains($e->getMessage(), 'socket closed')
        && ! str_contains($e->getMessage(), CbmsTestKit::PASSWORD));
    Exceptions::assertNotReported(fn (Throwable $e): bool => str_contains($e->getMessage(), CbmsTestKit::PASSWORD));
});

test('tenant staff see the sync status but never the internal error message', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-tenant-view.tenant-test');

    $saleId = $tenant->run(function (): int {
        $sale = CbmsTestKit::postSale();
        CbmsTestKit::forceLog(CbmsTestKit::logFor($sale), [
            'status' => CbmsInvoiceLog::STATUS_FAILED,
            'last_response_code' => 104,
            'error_message' => 'IRD rejected the document (code 104). INTERNAL-DETAIL-XYZ',
        ]);

        return (int) $sale->id;
    });

    $this->post('http://cbms-tenant-view.tenant-test/login', ['email' => CbmsTestKit::OWNER_EMAIL, 'password' => 'password']);

    $index = $this->get('http://cbms-tenant-view.tenant-test/sales')->assertOk();

    expect($index->getContent())->not->toContain('INTERNAL-DETAIL-XYZ');

    $show = $this->getJson("http://cbms-tenant-view.tenant-test/sales/{$saleId}")
        ->assertOk()
        ->assertJsonPath('cbms_status', CbmsInvoiceLog::STATUS_FAILED)
        ->assertJsonPath('cbms_needs_attention', true)
        ->assertJsonMissingPath('error_message')
        ->assertJsonMissingPath('cbms_invoice_log');

    expect($show->getContent())->not->toContain('INTERNAL-DETAIL-XYZ');
});

test('the sales returns list shows each credit note its CBMS sync status, never the error message', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-tenant-returns-view.tenant-test');

    $returnId = $tenant->run(function (): int {
        $return = CbmsTestKit::postReturn(CbmsTestKit::postSale());
        CbmsTestKit::forceLog(CbmsTestKit::logFor($return), [
            'status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW,
            'error_message' => 'IRD answered oddly. INTERNAL-RETURN-DETAIL',
        ]);

        return (int) $return->id;
    });

    $this->post('http://cbms-tenant-returns-view.tenant-test/login', ['email' => CbmsTestKit::OWNER_EMAIL, 'password' => 'password']);

    $response = $this->get('http://cbms-tenant-returns-view.tenant-test/sales-returns')->assertOk();
    $rows = collect($response->inertiaProps('returns.data'));

    expect($rows->firstWhere('id', $returnId)['cbms_status'] ?? null)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
        ->and($response->getContent())->not->toContain('INTERNAL-RETURN-DETAIL');
});

test('without IRD mode the sales returns list carries no CBMS status', function () {
    Queue::fake([SendCbmsDocumentJob::class]);
    $tenant = CbmsTestKit::tenant('cbms-tenant-returns-off.tenant-test', ['ird_mode_enabled' => false, 'cbms_enabled' => false]);

    $tenant->run(fn () => CbmsTestKit::postReturn(CbmsTestKit::postSale()));

    $this->post('http://cbms-tenant-returns-off.tenant-test/login', ['email' => CbmsTestKit::OWNER_EMAIL, 'password' => 'password']);

    $rows = $this->get('http://cbms-tenant-returns-off.tenant-test/sales-returns')->assertOk()->inertiaProps('returns.data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->not->toHaveKey('cbms_status');
});

test('the send job finds no tenant and does nothing for a deleted company, and carries no credentials', function () {
    $client = (new CbmsScriptedClient)->bind();
    $job = new SendCbmsDocumentJob(7, 'no-such-tenant');

    $job->handle(app(CbmsSendService::class));

    expect($client->calls)->toBe([])
        ->and(serialize($job))->not->toContain(CbmsTestKit::PASSWORD)
        ->and($job->tries)->toBe(1);
});

test('end to end on the sync queue: posting a bill reports it through the simulation client', function () {
    app()->instance(CbmsClientContract::class, new SimulationCbmsClient);
    $tenant = CbmsTestKit::tenant('cbms-e2e.tenant-test');

    $tenant->run(function (): void {
        $sale = CbmsTestKit::postSale();

        // The after-commit job ran inline and the request's tenant was restored.
        expect(tenant()?->getTenantKey())->not->toBeNull();

        $log = CbmsTestKit::logFor($sale);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and($log->last_response_code)->toBe(200)
            ->and(cbmsTMasterBill($sale)->sync_with_ird)->toBeTrue();
    });
});
