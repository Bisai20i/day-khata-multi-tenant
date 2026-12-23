<?php

use App\Models\PlatformAdmin;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

afterEach(function () {
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

test('a platform owner cannot delete a tenant or its database', function () {
    $owner = PlatformAdmin::factory()->create();

    $this->actingAs($owner, 'platform')->post(route('central.tenants.store'), [
        'company_name' => 'Keepme Inc',
        'subdomain' => 'keepme',
        'contact_email' => null,
        'admin_name' => 'Admin',
        'admin_email' => 'admin@keepme.test',
        'admin_password' => 'password123',
    ]);

    $tenant = Tenant::where('company_name', 'Keepme Inc')->firstOrFail();
    // Asked through tenancy's database manager so it holds on SQLite and MySQL.
    $database = $tenant->database();

    expect($database->manager()->databaseExists($database->getName()))->toBeTrue();

    // The URI still answers other verbs, so the refusal is a 405, not a 404.
    $this->actingAs($owner, 'platform')
        ->delete(route('central.tenants.show', $tenant))
        ->assertMethodNotAllowed();

    expect(Tenant::find($tenant->id))->not->toBeNull()
        ->and($database->manager()->databaseExists($database->getName()))->toBeTrue();
});

test('no route exists for deleting a tenant', function () {
    expect(Route::has('central.tenants.destroy'))->toBeFalse();
});
