<?php

use App\Enums\TenantStatus;
use App\Jobs\ProvisionTenant;
use App\Models\PlatformAdmin;
use App\Models\PlatformAdminActivityLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Stancl\JobPipeline\JobPipeline;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/** Throws the first time an $event for which $matches is true is fired. */
function failProvisioningOnce(string $event, Closure $matches): void
{
    $failed = false;

    Event::listen($event, function (object $fired) use (&$failed, $matches): void {
        if (! $failed && $matches($fired)) {
            $failed = true;

            throw new RuntimeException('Simulated provisioning failure');
        }
    });
}

/** Stops the migrations partway, before the users table is created. */
function failOnThirdMigration(): void
{
    $started = 0;

    failProvisioningOnce(MigrationStarted::class, function () use (&$started): bool {
        return ++$started === 3;
    });
}

function resumeTestTenant(string $companyName): Tenant
{
    $tenant = new Tenant(['company_name' => $companyName, 'status' => TenantStatus::Provisioning]);
    $tenant->pending_admin = resumeTestPendingAdmin();

    return $tenant;
}

/** @return array<string, string> */
function resumeTestPendingAdmin(): array
{
    return [
        'name' => 'First Admin',
        'email' => 'first@resume.test',
        'password' => bcrypt('password123'),
        'domain' => 'resume.localhost',
    ];
}

/**
 * Saves a tenant whose real provisioning run (the sync queue in tests) fails
 * on the failure registered beforehand.
 */
function tenantWithFailedProvisioning(string $companyName): Tenant
{
    $tenant = resumeTestTenant($companyName);

    expect(fn () => $tenant->save())->toThrow(RuntimeException::class, 'Simulated provisioning failure');

    return Tenant::where('company_name', $companyName)->firstOrFail();
}

/** @return array<string, mixed> */
function seededData(Tenant $tenant): array
{
    return $tenant->run(fn (): array => [
        'counts' => collect([
            'roles', 'branches', 'stores', 'account_heads', 'account_groups', 'account_subgroups',
            'accounts', 'hr_pay_components', 'customers', 'users', 'migrations',
        ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all(),
        'codes' => DB::table('accounts')->orderBy('code')->pluck('name', 'code')->all(),
    ]);
}

test('retrying finishes a tenant whose migrations stopped partway', function () {
    $admin = PlatformAdmin::factory()->create();

    $reference = resumeTestTenant('Reference Co');
    $reference->save();

    failOnThirdMigration();
    $tenant = tenantWithFailedProvisioning('Half Migrated Co');

    expect($tenant->databaseExists())->toBeTrue()
        ->and($tenant->status)->toBe(TenantStatus::Provisioning)
        ->and($tenant->pending_admin)->not->toBeNull();

    // The failure is recorded centrally and shown, although the tenant
    // database has no users table to read the owner from.
    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.show', $tenant))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenant.provisioning_error', 'Simulated provisioning failure'));

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', 'Provisioning retried.');

    $fresh = $tenant->fresh();
    expect($fresh->status)->toBe(TenantStatus::Active)
        ->and($fresh->pending_admin)->toBeNull()
        ->and($fresh->needsProvisioning())->toBeFalse()
        ->and(seededData($fresh))->toBe(seededData($reference->fresh()))
        ->and($fresh->run(fn () => User::where('email', 'first@resume.test')->value('is_owner')))->toBeTruthy();
});

test('seeding that fails partway leaves nothing behind and is completed by a retry', function () {
    $admin = PlatformAdmin::factory()->create();

    $reference = resumeTestTenant('Reference Co');
    $reference->save();

    // The walk-in customer is the last row seeded.
    failProvisioningOnce(QueryExecuted::class, fn (QueryExecuted $query): bool => preg_match('/^insert into .customers./', $query->sql) === 1);
    $tenant = tenantWithFailedProvisioning('Half Seeded Co');

    expect($tenant->run(fn (): int => Role::count() + DB::table('accounts')->count()))->toBe(0);

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', 'Provisioning retried.');

    expect($tenant->fresh()->status)->toBe(TenantStatus::Active)
        ->and(seededData($tenant->fresh()))->toBe(seededData($reference->fresh()));
});

test('a retry after the admin user was already created adds nothing twice', function () {
    $tenant = resumeTestTenant('Nearly Done Co');
    $tenant->save();
    $tenant = $tenant->fresh();
    $before = seededData($tenant);

    // As if the last run died just before it saved the tenant as finished.
    $tenant->status = TenantStatus::Provisioning;
    $tenant->pending_admin = resumeTestPendingAdmin();
    $tenant->save();

    (new ProvisionTenant($tenant))->handle();

    expect($tenant->fresh()->status)->toBe(TenantStatus::Active)
        ->and($tenant->fresh()->pending_admin)->toBeNull()
        ->and(seededData($tenant->fresh()))->toBe($before);
});

test('a retry that fails again is recorded and shown', function () {
    $admin = PlatformAdmin::factory()->create();

    failOnThirdMigration();
    $tenant = tenantWithFailedProvisioning('Fails Twice Co');

    failOnThirdMigration();
    expect(fn () => (new ProvisionTenant($tenant))->handle())->toThrow(RuntimeException::class);

    // Tenancy must not stay initialized: the log lives in the central database.
    expect(tenancy()->initialized)->toBeFalse();

    failOnThirdMigration();
    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', 'Provisioning failed: Simulated provisioning failure');

    expect(PlatformAdminActivityLog::where('tenant_id', $tenant->id)->where('action', 'provisioning.failed')->count())->toBe(2)
        ->and($tenant->fresh()->status)->toBe(TenantStatus::Provisioning);
});

test('a failure raised while tenancy is still initialized is recorded centrally', function () {
    $tenant = resumeTestTenant('Timed Out Co');
    $tenant->save();
    $tenant = $tenant->fresh();

    // What a queue worker's timeout does: JobFailed is fired from inside the
    // running step, before ProvisionTenant can end tenancy.
    $pipeline = JobPipeline::make([ProvisionTenant::class])->send(fn (): Tenant => $tenant)->executable([$tenant]);
    $payload = json_encode(['displayName' => JobPipeline::class, 'data' => ['command' => serialize($pipeline)]]);

    tenancy()->initialize($tenant);
    event(new JobFailed('sync', new SyncJob(app(), $payload, 'sync', 'default'), new RuntimeException('Timed out')));

    expect(tenancy()->initialized)->toBeFalse()
        ->and(PlatformAdminActivityLog::where('tenant_id', $tenant->id)->where('action', 'provisioning.failed')->count())->toBe(1);
});

test('a tenant cannot be forced active while provisioning is in progress', function () {
    $owner = PlatformAdmin::factory()->create();

    failOnThirdMigration();
    $tenant = tenantWithFailedProvisioning('Too Early Co');

    $lock = Cache::lock(ProvisionTenant::lockName($tenant->id), 60);
    $lock->get();

    $this->actingAs($owner, 'platform')->post(route('central.tenants.force-active', $tenant));

    expect($tenant->fresh()->status)->toBe(TenantStatus::Provisioning);

    $lock->release();
});

test('re-provisioning a suspended tenant keeps it suspended, also after a failed attempt', function () {
    $admin = PlatformAdmin::factory()->create();

    $tenant = resumeTestTenant('Suspended Co');
    $tenant->save();
    $tenant = $tenant->fresh();
    $tenant->database()->manager()->deleteDatabase($tenant);
    $tenant->update(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);

    failOnThirdMigration();
    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', 'Provisioning failed: Simulated provisioning failure');

    expect($tenant->fresh()->databaseExists())->toBeTrue()
        ->and($tenant->fresh()->status)->toBe(TenantStatus::Suspended);

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.show', $tenant))
        ->assertInertia(fn ($page) => $page
            ->where('tenant.database_missing', true)
            ->where('tenant.provisioning_error', 'Simulated provisioning failure'));

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', 'Provisioning retried.');

    $fresh = $tenant->fresh();
    expect($fresh->status)->toBe(TenantStatus::Suspended)
        ->and($fresh->suspended_at)->not->toBeNull()
        ->and($fresh->needsProvisioning())->toBeFalse()
        ->and($fresh->run(fn (): int => Role::count()))->toBe(3);
});

test('a leftover provisioning job does not touch a tenant with a working database', function (TenantStatus $status) {
    $tenant = resumeTestTenant('Working Co');
    $tenant->save();
    $tenant = $tenant->fresh();
    $tenant->update(['status' => $status]);
    $tenant->run(fn () => Role::where('slug', 'cashier')->delete());

    (new ProvisionTenant($tenant))->handle();

    expect($tenant->fresh()->status)->toBe($status)
        ->and($tenant->run(fn (): int => Role::count()))->toBe(2);
})->with([TenantStatus::Active, TenantStatus::Suspended]);

test('provisioning is not retried while another run is still in progress', function () {
    $admin = PlatformAdmin::factory()->create();

    failOnThirdMigration();
    $tenant = tenantWithFailedProvisioning('Busy Co');

    $lock = Cache::lock(ProvisionTenant::lockName($tenant->id), 60);
    expect($lock->get())->toBeTrue();

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.retry-provisioning', $tenant))
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'already running'));

    expect(fn () => (new ProvisionTenant($tenant))->handle())->toThrow(RuntimeException::class, 'already running');

    expect($tenant->fresh()->status)->toBe(TenantStatus::Provisioning)
        ->and(PlatformAdminActivityLog::where('tenant_id', $tenant->id)->where('action', 'tenant.retry_provisioning')->exists())->toBeFalse();

    $lock->release();
});
