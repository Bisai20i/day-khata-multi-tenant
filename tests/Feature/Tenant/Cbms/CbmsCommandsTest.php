<?php

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Sale;
use App\Models\Tenant;
use App\Support\Cbms\CbmsResult;
use App\Support\Cbms\CbmsSendService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\Cbms\CbmsScriptedClient;
use Tests\Feature\Tenant\Cbms\CbmsTestKit;

/**
 * The scheduled cbms:* commands: they loop the active tenants from the
 * central context, skip companies that do not report to CBMS, and drive
 * CbmsSendService inside each tenant. The send job is faked so only the
 * commands send anything, through a scripted client.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    CbmsTestKit::freezeTime();
    Queue::fake([SendCbmsDocumentJob::class]);
});

afterEach(function () {
    tenancy()->end();
    Carbon::setTestNow();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * @return array{bill: int, return: int}
 */
function cbmsTCommandBillAndReturn(Tenant $tenant): array
{
    return $tenant->run(function (): array {
        $sale = CbmsTestKit::postSale();
        $return = CbmsTestKit::postReturn($sale);

        return ['bill' => (int) CbmsTestKit::logFor($sale)->id, 'return' => (int) CbmsTestKit::logFor($return)->id];
    });
}

function cbmsTCommandStatus(Tenant $tenant, int $logId): string
{
    return $tenant->run(fn (): string => (string) CbmsInvoiceLog::query()->whereKey($logId)->value('status'));
}

test('cbms:send-pending sends pending bills and then their credit notes for a reporting tenant', function () {
    $client = (new CbmsScriptedClient(200, 200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-cmd-send.tenant-test');
    $ids = cbmsTCommandBillAndReturn($tenant);
    $key = $tenant->getTenantKey();

    $this->artisan('cbms:send-pending', ['--tenant' => $key])
        ->expectsOutputToContain("Tenant {$key}: sent=2, failed=0, needs_review=0, skipped=0, deferred=0, total=2")
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $ids['bill']))->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and(cbmsTCommandStatus($tenant, $ids['return']))->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL, CbmsResult::DOCUMENT_BILL_RETURN]);
});

test('cbms:send-pending --type=billreturn leaves bills alone and defers a credit note whose bill is unsent', function () {
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-cmd-type.tenant-test');
    $ids = cbmsTCommandBillAndReturn($tenant);

    $this->artisan('cbms:send-pending', ['--tenant' => $tenant->getTenantKey(), '--type' => 'billreturn'])
        ->expectsOutputToContain('deferred=1')
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $ids['bill']))->toBe(CbmsInvoiceLog::STATUS_PENDING)
        ->and(cbmsTCommandStatus($tenant, $ids['return']))->toBe(CbmsInvoiceLog::STATUS_PENDING)
        ->and($client->calls)->toBe([]);
});

test('cbms:send-pending skips a tenant that does not report to CBMS', function () {
    $client = (new CbmsScriptedClient)->bind();
    $tenant = CbmsTestKit::tenant('cbms-cmd-off.tenant-test');
    $ids = cbmsTCommandBillAndReturn($tenant);
    $tenant->run(fn () => CompanySetting::current()->update(['cbms_enabled' => false]));
    $key = $tenant->getTenantKey();

    $this->artisan('cbms:send-pending', ['--tenant' => $key])
        ->expectsOutputToContain("Tenant {$key}: skipped, CBMS reporting is not enabled.")
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $ids['bill']))->toBe(CbmsInvoiceLog::STATUS_PENDING)
        ->and($client->calls)->toBe([]);
});

test('the cbms commands reject bad options and unknown tenants before touching any tenant', function (string $command, array $options, string $message) {
    $this->artisan($command, $options)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'unknown type' => ['cbms:send-pending', ['--type' => 'invoice'], '--type must be "bill" or "billreturn".'],
    'zero limit' => ['cbms:send-pending', ['--limit' => '0'], '--limit must be a whole number of at least 1.'],
    'text limit' => ['cbms:retry-failed', ['--limit' => 'many'], '--limit must be a whole number of at least 1.'],
    'zero since' => ['cbms:queue-pending', ['--since' => '0'], '--since must be a whole number of at least 1.'],
    'unknown tenant' => ['cbms:send-pending', ['--tenant' => 'no-such-tenant'], 'Tenant no-such-tenant was not found or is not active.'],
]);

test('cbms:retry-failed recovers stale claims, requeues transport failures and sends them, and leaves IRD rejections failed', function () {
    $client = (new CbmsScriptedClient(200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-cmd-retry.tenant-test');

    $ids = $tenant->run(function (): array {
        $make = fn (array $state): int => (int) CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), $state)->id;

        return [
            'unreachable' => $make([
                'status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => 1, 'last_response_code' => null,
                'error_message' => CbmsSendService::UNREACHABLE_MARKER.' (HTTP 504); will be retried automatically.',
            ]),
            'rejected' => $make([
                'status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => 1, 'last_response_code' => 104,
                'error_message' => 'IRD rejected the document (code 104).',
            ]),
            'stale' => $make([
                'status' => CbmsInvoiceLog::STATUS_SYNCING, 'claim_token' => 'lost', 'claimed_at' => now()->subHour(),
            ]),
        ];
    });

    $this->artisan('cbms:retry-failed', ['--tenant' => $tenant->getTenantKey()])
        ->expectsOutputToContain('stale_recovered=1, requeued_unreachable=1, requeued_credentials=0, sent=1')
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $ids['unreachable']))->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and(cbmsTCommandStatus($tenant, $ids['rejected']))->toBe(CbmsInvoiceLog::STATUS_FAILED)
        ->and(cbmsTCommandStatus($tenant, $ids['stale']))->toBe(CbmsInvoiceLog::STATUS_FAILED)
        ->and($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL]);
});

test('cbms:retry-failed requeues a credentials-missing failure only once the credentials are back', function () {
    $client = (new CbmsScriptedClient(200))->bind();
    $tenant = CbmsTestKit::tenant('cbms-cmd-creds.tenant-test', ['cbms_password' => null]);

    $logId = $tenant->run(fn (): int => (int) app(CbmsSendService::class)
        ->sendLog(CbmsTestKit::logFor(CbmsTestKit::postSale())->id)->id);

    expect(cbmsTCommandStatus($tenant, $logId))->toBe(CbmsInvoiceLog::STATUS_FAILED);

    $this->artisan('cbms:retry-failed', ['--tenant' => $tenant->getTenantKey()])
        ->expectsOutputToContain('requeued_credentials=0')
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $logId))->toBe(CbmsInvoiceLog::STATUS_FAILED)
        ->and($client->calls)->toBe([]);

    $tenant->run(fn () => CompanySetting::current()->update(['cbms_password' => CbmsTestKit::PASSWORD]));

    $this->artisan('cbms:retry-failed', ['--tenant' => $tenant->getTenantKey()])
        ->expectsOutputToContain('requeued_credentials=1')
        ->assertSuccessful();

    expect(cbmsTCommandStatus($tenant, $logId))->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and($client->endpoints())->toBe([CbmsResult::DOCUMENT_BILL]);
});

test('cbms:queue-pending queues recent posted documents that have no log, and only recent ones', function () {
    $tenant = CbmsTestKit::tenant('cbms-cmd-queue.tenant-test', ['cbms_enabled' => false]);

    $ids = $tenant->run(function (): array {
        $recent = CbmsTestKit::postSale();
        $recentReturn = CbmsTestKit::postReturn($recent);
        $old = CbmsTestKit::postSale();
        Sale::query()->whereKey($old->id)->update(['created_at' => now()->subDays(10)]);

        expect(CbmsInvoiceLog::query()->count())->toBe(0);

        CompanySetting::current()->update(['cbms_enabled' => true]);

        return ['recent' => (int) $recent->id, 'return' => (int) $recentReturn->id, 'old' => (int) $old->id];
    });

    $this->artisan('cbms:queue-pending', ['--tenant' => $tenant->getTenantKey()])
        ->expectsOutputToContain('bills_queued=1, returns_queued=1')
        ->assertSuccessful();

    $tenant->run(function () use ($ids): void {
        expect(CbmsInvoiceLog::query()->where('sale_id', $ids['recent'])->value('status'))->toBe(CbmsInvoiceLog::STATUS_PENDING)
            ->and(CbmsInvoiceLog::query()->where('sales_return_id', $ids['return'])->value('document_type'))->toBe(CbmsInvoiceLog::DOCUMENT_BILL_RETURN)
            ->and(CbmsInvoiceLog::query()->where('sale_id', $ids['old'])->exists())->toBeFalse();
    });

    // Idempotent: a second run finds nothing new.
    $this->artisan('cbms:queue-pending', ['--tenant' => $tenant->getTenantKey()])
        ->expectsOutputToContain('bills_queued=0, returns_queued=0')
        ->assertSuccessful();

    $this->artisan('cbms:queue-pending', ['--tenant' => $tenant->getTenantKey(), '--since' => '30'])
        ->expectsOutputToContain('bills_queued=1, returns_queued=0')
        ->assertSuccessful();
});
