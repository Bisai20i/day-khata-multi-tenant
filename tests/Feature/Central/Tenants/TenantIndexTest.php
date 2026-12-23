<?php

use App\Enums\TenantStatus;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

afterEach(function () {
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * Constructed directly rather than through the real provisioning HTTP flow -
 * these tests only care about Tenant::index()'s own search/pagination
 * behaviour, not provisioning itself. Queue::fake() keeps the tenant at
 * the given status without ever touching the real TenantCreated pipeline, same
 * technique ProvisioningFailureTest/TenantSuspensionTest already use.
 */
function makeIndexTestTenant(string $companyName, ?string $domain = null, ?string $contactEmail = null, TenantStatus $status = TenantStatus::Active): Tenant
{
    Queue::fake();

    $tenant = new Tenant([
        'company_name' => $companyName,
        'status' => $status,
        'contact_email' => $contactEmail,
    ]);
    $tenant->save();

    if ($domain !== null) {
        $tenant->domains()->create(['domain' => $domain]);
    }

    return $tenant->fresh();
}

test('a guest cannot access the tenant list', function () {
    $this->get(route('central.tenants.index'))->assertRedirect(route('login'));
});

test('searching by company name narrows results', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc', 'acme.localhost');
    makeIndexTestTenant('Globex Inc', 'globex.localhost');

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['search' => 'Acme']))
        ->assertInertia(fn ($page) => $page
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Acme Inc'));
});

test('searching by domain narrows results', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc', 'acme.localhost');
    makeIndexTestTenant('Globex Inc', 'globex.localhost');

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['search' => 'globex']))
        ->assertInertia(fn ($page) => $page
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Globex Inc'));
});

test('searching by contact email narrows results', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc', 'acme.localhost', 'billing@acme.test');
    makeIndexTestTenant('Globex Inc', 'globex.localhost', 'billing@globex.test');

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['search' => 'billing@acme.test']))
        ->assertInertia(fn ($page) => $page
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Acme Inc'));
});

test('a search with no matches returns an empty page, not an error', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc', 'acme.localhost');

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['search' => 'nonexistent-co']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenants.total', 0));
});

test('pagination works: a second page is reachable', function () {
    $admin = PlatformAdmin::factory()->create();

    for ($i = 1; $i <= 30; $i++) {
        makeIndexTestTenant("Tenant {$i}", "tenant{$i}.localhost");
    }

    $firstPage = $this->actingAs($admin, 'platform')->get(route('central.tenants.index'));
    $firstPage->assertOk();
    $firstPage->assertInertia(fn ($page) => $page
        ->where('tenants.total', 30)
        ->where('tenants.last_page', 2)
        ->has('tenants.data', 25));

    $secondPage = $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['page' => 2]));
    $secondPage->assertOk();
    $secondPage->assertInertia(fn ($page) => $page
        ->where('tenants.current_page', 2)
        ->has('tenants.data', 5));
});

test('a guest cannot access the inactive tenant list', function () {
    $this->get(route('central.tenants.inactive'))->assertRedirect(route('login'));
});

test('the active list has active and provisioning tenants but no suspended ones', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc');
    makeIndexTestTenant('Initech Inc', status: TenantStatus::Provisioning);
    makeIndexTestTenant('Globex Inc', status: TenantStatus::Suspended);

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index'))
        ->assertInertia(fn ($page) => $page
            ->component('Central/Tenants/Index')
            ->where('list', 'active')
            ->where('tenants.total', 2)
            ->where('tenants.data', fn ($tenants) => collect($tenants)->pluck('company_name')->sort()->values()->all() === ['Acme Inc', 'Initech Inc'])
            ->where('statusOptions', fn ($options) => collect($options)->pluck('value')->all() === ['active', 'provisioning']));
});

test('the active list can be filtered by status', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc');
    makeIndexTestTenant('Initech Inc', status: TenantStatus::Provisioning);

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['status' => 'provisioning']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.status', 'provisioning')
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Initech Inc'));
});

test('a suspended status filter does not leak suspended tenants into the active list', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc');
    makeIndexTestTenant('Globex Inc', status: TenantStatus::Suspended);

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.index', ['status' => 'suspended']))
        ->assertInertia(fn ($page) => $page
            ->where('filters.status', null)
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Acme Inc'));
});

test('the inactive list has suspended tenants only, whatever status is asked for', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Inc');
    makeIndexTestTenant('Initech Inc', status: TenantStatus::Provisioning);
    makeIndexTestTenant('Globex Inc', status: TenantStatus::Suspended);

    foreach ([[], ['status' => 'active']] as $query) {
        $this->actingAs($admin, 'platform')
            ->get(route('central.tenants.inactive', $query))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Central/Tenants/Index')
                ->where('list', 'inactive')
                ->where('tenants.total', 1)
                ->where('tenants.data.0.company_name', 'Globex Inc'));
    }
});

test('searching the inactive list stays within suspended tenants', function () {
    $admin = PlatformAdmin::factory()->create();
    makeIndexTestTenant('Acme Trading', 'acme-trading.localhost');
    makeIndexTestTenant('Acme Stores', 'acme-stores.localhost', status: TenantStatus::Suspended);
    makeIndexTestTenant('Globex Inc', 'globex.localhost', status: TenantStatus::Suspended);

    $this->actingAs($admin, 'platform')
        ->get(route('central.tenants.inactive', ['search' => 'acme']))
        ->assertInertia(fn ($page) => $page
            ->where('tenants.total', 1)
            ->where('tenants.data.0.company_name', 'Acme Stores'));
});
