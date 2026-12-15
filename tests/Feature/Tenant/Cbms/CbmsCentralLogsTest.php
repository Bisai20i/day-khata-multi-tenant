<?php

use App\Jobs\SendCbmsDocumentJob;
use App\Models\CbmsInvoiceLog;
use App\Models\MasterBill;
use App\Models\PlatformAdmin;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use App\Support\Cbms\CbmsLogResolution;
use App\Support\Cbms\CbmsSendService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Tenant\Cbms\CbmsScriptedClient;
use Tests\Feature\Tenant\Cbms\CbmsTestKit;

/**
 * Central (platform admin) CBMS log screens: list, detail, Retry and
 * "Mark as sent" (routes/central-cbms-logs.php, CbmsLogController,
 * CbmsLogResolution). Any platform admin may view the list and detail, but
 * retry and mark-sent are platform-OWNER only (`can:platform-owner` on the
 * routes plus a check in the controller; ird.md 16.14) - a support admin gets
 * 403 - and both actions are audited in PlatformAdminActivityLog.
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

function cbmsTCentralUrl(string $name, Tenant $tenant, ?int $logId = null): string
{
    $parameters = ['tenant' => $tenant];

    if ($logId !== null) {
        $parameters['log'] = $logId;
    }

    return 'http://localhost'.route("central.tenants.cbms-logs.{$name}", $parameters, false);
}

/**
 * A bill whose log is in the given state. Returns its log id.
 *
 * @param  array<string, mixed>  $state
 */
function cbmsTCentralBillLog(Tenant $tenant, array $state): int
{
    return $tenant->run(fn (): int => (int) CbmsTestKit::forceLog(CbmsTestKit::logFor(CbmsTestKit::postSale()), $state)->id);
}

function cbmsTCentralLog(Tenant $tenant, int $logId): CbmsInvoiceLog
{
    return $tenant->run(fn (): CbmsInvoiceLog => CbmsInvoiceLog::query()->findOrFail($logId));
}

test('guests are sent to the login page and cannot retry or mark a log sent', function () {
    $tenant = CbmsTestKit::tenant('cbms-central-guest.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_FAILED]);

    $this->get(cbmsTCentralUrl('index', $tenant))->assertRedirect();
    $this->get(cbmsTCentralUrl('show', $tenant, $logId))->assertRedirect();
    $this->post(cbmsTCentralUrl('retry', $tenant, $logId))->assertRedirect();
    $this->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Checked the portal', 'confirm' => '1'])->assertRedirect();

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
});

test('a platform admin sees the log list with status counts and filters', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-index.tenant-test');
    cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_FAILED, 'error_message' => 'IRD rejected the document (code 104).']);
    cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_SENT]);

    $this->actingAs($admin, 'platform')
        ->get(cbmsTCentralUrl('index', $tenant))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Central/Tenants/CbmsLogs/Index')
            ->has('logs.data', 2)
            ->where('counts.failed', 1)
            ->where('counts.sent', 1)
            ->where('counts.pending', 0)
            ->where('cbmsEnabled', true)
            ->where('irdModeEnabled', true));

    $this->actingAs($admin, 'platform')
        ->get(cbmsTCentralUrl('index', $tenant).'?status=failed')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('logs.data', 1)
            ->where('logs.data.0.status', CbmsInvoiceLog::STATUS_FAILED)
            ->where('logs.data.0.total_sales', '1130.00')
            ->where('filters.status', 'failed'));
});

test('the detail page strips any CBMS login from the stored payload', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-show.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, [
        'status' => CbmsInvoiceLog::STATUS_FAILED,
        'request_payload' => json_encode(['username' => CbmsTestKit::USERNAME, 'password' => CbmsTestKit::PASSWORD, 'seller_pan' => CbmsTestKit::SELLER_PAN, 'total_sales' => '1130.00']),
    ]);

    $response = $this->actingAs($admin, 'platform')
        ->get(cbmsTCentralUrl('show', $tenant, $logId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Central/Tenants/CbmsLogs/Show')
            ->where('log.id', $logId)
            ->where('log.request_payload.seller_pan', CbmsTestKit::SELLER_PAN)
            ->where('log.request_payload.total_sales', '1130.00')
            ->missing('log.request_payload.password')
            ->missing('log.request_payload.username')
            ->where('canRetry', true)
            ->where('canMarkSent', true));

    expect($response->getContent())->not->toContain(CbmsTestKit::PASSWORD);
});

test('retrying a failed log re-sends it, records the outcome and audits the action', function () {
    $client = (new CbmsScriptedClient(200))->bind();
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-retry.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, [
        'status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => 1, 'last_response_code' => 104,
        'error_message' => 'IRD rejected the document (code 104).',
    ]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('retry', $tenant, $logId))
        ->assertRedirect(cbmsTCentralUrl('show', $tenant, $logId))
        ->assertSessionHas('status', 'Sent to IRD.');

    $log = cbmsTCentralLog($tenant, $logId);
    $audit = PlatformAdminActivityLog::query()->where('action', 'cbms.retry')->sole();

    expect($log->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and($log->attempts)->toBe(2)
        ->and($log->last_response_code)->toBe(200)
        ->and($client->calls)->toHaveCount(1)
        ->and((string) $audit->tenant_id)->toBe((string) $tenant->getTenantKey())
        ->and($audit->platform_admin_id)->toEqual($admin->id)
        ->and($audit->metadata)->toBe(['log_id' => $logId, 'result' => CbmsInvoiceLog::STATUS_SENT]);
});

test('a retry IRD rejects again is shown as an error and still audited', function () {
    (new CbmsScriptedClient(104))->bind();
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-retry-fail.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('retry', $tenant, $logId))
        ->assertSessionHasErrors('retry')
        ->assertSessionMissing('status');

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe(CbmsInvoiceLog::STATUS_FAILED)
        ->and(PlatformAdminActivityLog::query()->where('action', 'cbms.retry')->sole()->metadata['result'])->toBe(CbmsInvoiceLog::STATUS_FAILED);
});

test('only failed or needs-review logs can be retried', function (string $status) {
    $client = (new CbmsScriptedClient)->bind();
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant("cbms-central-retry-{$status}.tenant-test");
    $logId = cbmsTCentralBillLog($tenant, ['status' => $status, 'claim_token' => $status === CbmsInvoiceLog::STATUS_SYNCING ? 'busy' : null]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('retry', $tenant, $logId))
        ->assertSessionHasErrors('retry');

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe($status)
        ->and($client->calls)->toBe([])
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
})->with([CbmsInvoiceLog::STATUS_PENDING, CbmsInvoiceLog::STATUS_SYNCING, CbmsInvoiceLog::STATUS_SENT, CbmsInvoiceLog::STATUS_SKIPPED]);

test('mark-sent needs a note and an explicit confirmation', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-mark-validate.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'ok'])
        ->assertSessionHasErrors(['note', 'confirm']);

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
});

test('marking a bill sent keeps the IRD record, refreshes Schedule 5, audits it and dispatches the credit notes waiting on it', function () {
    $admin = PlatformAdmin::factory()->create(['name' => 'Asha Admin', 'email' => 'asha@platform.test']);
    $tenant = CbmsTestKit::tenant('cbms-central-mark.tenant-test');

    $ids = $tenant->run(function (): array {
        $sale = CbmsTestKit::postSale();
        $return = CbmsTestKit::postReturn($sale);
        $billLog = CbmsTestKit::forceLog(CbmsTestKit::logFor($sale), [
            'status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'attempts' => 1, 'last_response_code' => 101,
            'error_message' => 'IRD says this bill number was already reported (code 101); check the IRD portal before retrying.',
        ]);

        return ['sale' => (int) $sale->id, 'bill' => (int) $billLog->id, 'return' => (int) CbmsTestKit::logFor($return)->id];
    });

    // Forget the jobs the postings dispatched: only the mark-sent dispatch counts below.
    Queue::fake([SendCbmsDocumentJob::class]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $ids['bill']), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertRedirect(cbmsTCentralUrl('show', $tenant, $ids['bill']))
        ->assertSessionHas('status', 'Marked as sent. Any credit notes waiting on this bill have been queued.');

    $tenant->run(function () use ($ids): void {
        $log = CbmsInvoiceLog::query()->findOrFail($ids['bill']);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
            ->and($log->sent_at)->not->toBeNull()
            ->and($log->error_message)->toStartWith(CbmsLogResolution::MANUAL_SENT_MARKER.' by Asha Admin (asha@platform.test)')
            ->and($log->error_message)->toContain('Found on the IRD portal')
            // The last real IRD answer stays visible.
            ->and($log->last_response_code)->toBe(101)
            ->and($log->attempts)->toBe(1)
            ->and(MasterBill::withoutGlobalScopes()->where('sale_id', $ids['sale'])->value('sync_with_ird'))->toBeTruthy()
            ->and(CbmsInvoiceLog::query()->findOrFail($ids['return'])->status)->toBe(CbmsInvoiceLog::STATUS_PENDING);
    });

    Queue::assertPushed(SendCbmsDocumentJob::class, 1);
    Queue::assertPushed(SendCbmsDocumentJob::class, fn (SendCbmsDocumentJob $job): bool => $job->logId === $ids['return']
        && $job->tenantId === (string) $tenant->getTenantKey());

    $audit = PlatformAdminActivityLog::query()->where('action', 'cbms.mark_sent')->sole();

    expect((string) $audit->tenant_id)->toBe((string) $tenant->getTenantKey())
        ->and($audit->platform_admin_id)->toEqual($admin->id)
        ->and($audit->metadata)->toBe(['log_id' => $ids['bill'], 'note' => 'Found on the IRD portal']);
});

test('mark-sent is one conditional update: a row that is not failed or needs-review is refused', function (string $status) {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant("cbms-central-mark-{$status}.tenant-test");
    $logId = cbmsTCentralBillLog($tenant, ['status' => $status]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertSessionHasErrors('note');

    $log = cbmsTCentralLog($tenant, $logId);

    expect($log->status)->toBe($status)
        ->and((string) $log->error_message)->not->toContain(CbmsLogResolution::MANUAL_SENT_MARKER)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
})->with([CbmsInvoiceLog::STATUS_PENDING, CbmsInvoiceLog::STATUS_SYNCING, CbmsInvoiceLog::STATUS_SENT, CbmsInvoiceLog::STATUS_SKIPPED]);

test('a support platform admin can view a log but cannot retry or mark it sent', function () {
    $admin = PlatformAdmin::factory()->support()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-support-role.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW]);

    $this->actingAs($admin, 'platform')
        ->get(cbmsTCentralUrl('show', $tenant, $logId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canRetry', false)
            ->where('canMarkSent', false));

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('retry', $tenant, $logId))
        ->assertForbidden();

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertForbidden();

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
});

test('an owner sees retry and mark-sent offered on a resolvable log', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-owner-role.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_FAILED]);

    $this->actingAs($admin, 'platform')
        ->get(cbmsTCentralUrl('show', $tenant, $logId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canRetry', true)
            ->where('canMarkSent', true));
});

test('mark-sent is refused when the sale has been cancelled since the send', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-mark-cancelled.tenant-test');

    $logId = $tenant->run(function (): int {
        $sale = CbmsTestKit::postSale();
        $sale->cancel(CbmsTestKit::owner(), 'Customer changed their mind');

        // A row IRD really answered, so only the cancellation can refuse it.
        return (int) CbmsTestKit::forceLog(CbmsTestKit::logFor($sale), [
            'status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'attempts' => 1, 'last_response_code' => 101,
        ])->id;
    });

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertSessionHasErrors('note');

    $log = cbmsTCentralLog($tenant, $logId);

    expect($log->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
        ->and((string) $log->error_message)->not->toContain(CbmsLogResolution::MANUAL_SENT_MARKER)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
});

test('mark-sent is refused for a row that was never offered to IRD', function (array $state) {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-mark-never-sent-'.md5(json_encode($state)).'.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, $state + ['attempts' => 0, 'last_response_code' => null, 'response_body' => null]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertSessionHasErrors(['note' => 'This CBMS log was never sent to IRD (no attempt and no IRD response is recorded), so IRD cannot hold this document. Fix the cause shown in its error message and use Retry instead of marking it as sent.']);

    $log = cbmsTCentralLog($tenant, $logId);

    expect($log->status)->toBe($state['status'])
        ->and($log->sent_at)->toBeNull()
        ->and((string) $log->error_message)->not->toContain(CbmsLogResolution::MANUAL_SENT_MARKER)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);
})->with([
    'credentials missing' => [['status' => CbmsInvoiceLog::STATUS_FAILED, 'error_message' => CbmsSendService::CREDENTIALS_MISSING_MARKER.': set the CBMS username, password and seller PAN for this company, then retry. Nothing was sent to IRD.']],
    'seller PAN missing' => [['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'error_message' => 'Seller PAN/VAT number is not set in company settings; the document cannot be reported to IRD.']],
    'unbuildable date' => [['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'error_message' => 'The invoice date is missing.']],
    'unexpected error before sending' => [['status' => CbmsInvoiceLog::STATUS_FAILED, 'error_message' => CbmsSendService::UNEXPECTED_ERROR_MARKER.'; nothing was sent to IRD.']],
]);

test('mark-sent accepts a row whose claim expired mid-send even though no attempt was counted', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-mark-stale.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, [
        'status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => 0, 'last_response_code' => null, 'response_body' => null,
        'error_message' => CbmsSendService::STALE_CLAIM_MARKER.' after 30 minutes; the document may or may not have reached IRD - check before resending.',
    ]);

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $logId), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status');

    expect(cbmsTCentralLog($tenant, $logId)->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and(PlatformAdminActivityLog::query()->where('action', 'cbms.mark_sent')->count())->toBe(1);
});

test('a credit note can only be marked sent once its original bill is sent', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-mark-return.tenant-test');

    $ids = $tenant->run(function (): array {
        $sale = CbmsTestKit::postSale();
        $return = CbmsTestKit::postReturn($sale);
        $returnLog = CbmsTestKit::forceLog(CbmsTestKit::logFor($return), [
            'status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'attempts' => 1, 'last_response_code' => 101,
        ]);
        $billLog = CbmsTestKit::forceLog(CbmsTestKit::logFor($sale), [
            'status' => CbmsInvoiceLog::STATUS_FAILED, 'attempts' => 1, 'last_response_code' => 104,
        ]);

        return ['bill' => (int) $billLog->id, 'return' => (int) $returnLog->id];
    });

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $ids['return']), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertSessionHasErrors(['note' => "The original bill of this credit note is not recorded as sent to IRD (its CBMS log is 'failed'), so the credit note cannot be marked as sent. Resolve the bill first."]);

    expect(cbmsTCentralLog($tenant, $ids['return'])->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
        ->and(PlatformAdminActivityLog::query()->count())->toBe(0);

    $tenant->run(fn () => CbmsInvoiceLog::query()->whereKey($ids['bill'])->update(['status' => CbmsInvoiceLog::STATUS_SENT, 'sent_at' => now()]));

    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, $ids['return']), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertRedirect(cbmsTCentralUrl('show', $tenant, $ids['return']))
        ->assertSessionHas('status', 'Marked as sent.');

    expect(cbmsTCentralLog($tenant, $ids['return'])->status)->toBe(CbmsInvoiceLog::STATUS_SENT)
        ->and(PlatformAdminActivityLog::query()->where('action', 'cbms.mark_sent')->sole()->metadata)
        ->toBe(['log_id' => $ids['return'], 'note' => 'Found on the IRD portal']);
});

test('the mark and its audit row are one unit: a failing audit write rolls the mark back', function () {
    $tenant = CbmsTestKit::tenant('cbms-central-mark-audit-fail.tenant-test');
    $logId = cbmsTCentralBillLog($tenant, ['status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW, 'attempts' => 1, 'last_response_code' => 101]);
    $auditedLogId = null;

    $tenant->run(function () use ($logId, &$auditedLogId): void {
        expect(fn () => app(CbmsLogResolution::class)->markSent($logId, 'Found on the IRD portal', 'tester', function (CbmsInvoiceLog $log) use (&$auditedLogId): void {
            $auditedLogId = (int) $log->id;

            throw new RuntimeException('audit store down');
        }))->toThrow(RuntimeException::class, 'audit store down');

        $log = CbmsInvoiceLog::query()->findOrFail($logId);

        expect($log->status)->toBe(CbmsInvoiceLog::STATUS_NEEDS_REVIEW)
            ->and($log->sent_at)->toBeNull()
            ->and((string) $log->error_message)->not->toContain(CbmsLogResolution::MANUAL_SENT_MARKER);
    });

    // The callback ran after the conditional UPDATE matched, inside the transaction.
    expect($auditedLogId)->toBe($logId);
});

test('an unknown log id is a 404 on every action', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = CbmsTestKit::tenant('cbms-central-404.tenant-test');

    $this->actingAs($admin, 'platform')->get(cbmsTCentralUrl('show', $tenant, 999999))->assertNotFound();
    $this->actingAs($admin, 'platform')->post(cbmsTCentralUrl('retry', $tenant, 999999))->assertNotFound();
    $this->actingAs($admin, 'platform')
        ->post(cbmsTCentralUrl('mark-sent', $tenant, 999999), ['note' => 'Found on the IRD portal', 'confirm' => '1'])
        ->assertNotFound();

    expect(PlatformAdminActivityLog::query()->count())->toBe(0);
});
