<?php

use App\Enums\TenantStatus;
use App\Mail\TenantSuspensionMail;
use App\Models\PlatformAdmin;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(RefreshDatabase::class);

afterEach(function () {
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * Provisions a tenant through the real HTTP endpoint (as an authenticated
 * platform admin) and returns it, so these tests exercise the same
 * provisioning flow as TenantProvisioningTest.
 */
function provisionSuspensionTestTenant(TestCase $test, PlatformAdmin $admin, string $subdomain): Tenant
{
    $test->actingAs($admin, 'platform')->post(route('central.tenants.store'), [
        'company_name' => ucfirst($subdomain).' Inc',
        'subdomain' => $subdomain,
        'contact_email' => null,
        'admin_name' => 'Admin',
        'admin_email' => "admin@{$subdomain}.test",
        'admin_password' => 'password123',
    ]);

    return Tenant::where('company_name', ucfirst($subdomain).' Inc')->firstOrFail();
}

test('suspending a tenant blocks requests to its domain with a 403', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = provisionSuspensionTestTenant($this, $admin, 'suspendme');

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.suspend', $tenant))
        ->assertRedirect(route('central.tenants.show', $tenant));

    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);
    expect($tenant->fresh()->suspended_at)->not->toBeNull();

    $this->get('http://suspendme.localhost/')->assertStatus(403);

    // Reverts the DB-connection/tenant-context switch the tenant-domain
    // request above left in place, so the central-DB query below actually
    // runs against the central connection - same convention as the ~58
    // tenant-side test files' afterEach(fn () => tenancy()->end()), applied
    // mid-test here since this test interleaves tenant- and central-domain
    // requests within a single method instead of only visiting a tenant
    // domain once at the very end.
    tenancy()->end();

    expect(PlatformAdminActivityLog::where('action', 'tenant.suspend')
        ->where('tenant_id', $tenant->id)
        ->where('platform_admin_id', $admin->id)
        ->exists())->toBeTrue();
});

test('resuming a suspended tenant restores access to its domain', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = provisionSuspensionTestTenant($this, $admin, 'resumeme');

    $this->actingAs($admin, 'platform')->post(route('central.tenants.suspend', $tenant));
    $this->get('http://resumeme.localhost/')->assertStatus(403);
    tenancy()->end();

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.resume', $tenant))
        ->assertRedirect(route('central.tenants.show', $tenant));

    expect($tenant->fresh()->status)->toBe(TenantStatus::Active);
    expect($tenant->fresh()->suspended_at)->toBeNull();

    // The tenant root route redirects guests to login rather than returning
    // a bare 200 (see routes/tenant.php) - a resumed, unauthenticated tenant
    // domain is reachable again, which here means "redirects to login", not 403.
    $this->get('http://resumeme.localhost/')->assertRedirect(route('tenant.login'));

    // See the comment on the first tenancy()->end() call above - this
    // request goes further into the tenant middleware stack than the
    // earlier 403 case (status is Active now), which does leave tenancy
    // initialized on the connection default afterward.
    tenancy()->end();

    expect(PlatformAdminActivityLog::where('action', 'tenant.resume')
        ->where('tenant_id', $tenant->id)
        ->where('platform_admin_id', $admin->id)
        ->exists())->toBeTrue();
});

test('suspending a tenant with a contact email sends it a suspension notice', function () {
    Mail::fake();

    $admin = PlatformAdmin::factory()->create();
    $tenant = provisionSuspensionTestTenant($this, $admin, 'notifyme');
    $tenant->update(['contact_email' => 'billing@notifyme.test']);

    $this->actingAs($admin, 'platform')->post(route('central.tenants.suspend', $tenant));

    Mail::assertSent(TenantSuspensionMail::class, fn (TenantSuspensionMail $mail) => $mail->hasTo('billing@notifyme.test'));
});

test('suspending a tenant with no contact email sends no suspension notice', function () {
    Mail::fake();

    $admin = PlatformAdmin::factory()->create();
    $tenant = provisionSuspensionTestTenant($this, $admin, 'nocontact');

    $this->actingAs($admin, 'platform')->post(route('central.tenants.suspend', $tenant));

    Mail::assertNotSent(TenantSuspensionMail::class);
});

test('a still-provisioning tenant can be neither resumed nor suspended', function (string $action) {
    // Keeps the tenant at Provisioning: the pipeline never runs.
    Queue::fake();

    $support = PlatformAdmin::factory()->support()->create();
    $tenant = provisionSuspensionTestTenant($this, $support, 'notready');

    $this->actingAs($support, 'platform')
        ->post(route("central.tenants.{$action}", $tenant))
        ->assertRedirect(route('central.tenants.show', $tenant));

    expect($tenant->fresh()->status)->toBe(TenantStatus::Provisioning)
        ->and($tenant->fresh()->suspended_at)->toBeNull()
        ->and(PlatformAdminActivityLog::where('action', "tenant.{$action}")->exists())->toBeFalse();
})->with(['resume', 'suspend']);

test('resuming an active tenant does nothing', function () {
    $admin = PlatformAdmin::factory()->create();
    $tenant = provisionSuspensionTestTenant($this, $admin, 'alreadyon');

    $this->actingAs($admin, 'platform')
        ->post(route('central.tenants.resume', $tenant))
        ->assertSessionHas('status', 'Only a suspended tenant can be resumed.');

    expect(PlatformAdminActivityLog::where('action', 'tenant.resume')->exists())->toBeFalse();
});
