<?php

use App\Models\ItemCategory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Quick add of a category from the bill screens' "New item" popup
|--------------------------------------------------------------------------
|
| The popup on New sale / New purchase posts to /item-categories with
| `quick_add`; the user must land back on the bill's page, whose
| `itemCategories` prop then carries the new category so it can be selected.
|
*/

afterEach(function () {
    tenancy()->end();
});

/** @param  array<int, string>|null  $permissions  Null signs in the owner. */
function provisionBillCategoryTenant(string $domain, ?array $permissions = null): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Acme Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $email = $tenant->run(fn (): string => $permissions === null
        ? User::factory()->create()->email
        : userWithPermissions($permissions)->email);

    test()->post("http://{$domain}/login", ['email' => $email, 'password' => 'password']);

    return $tenant;
}

dataset('bill screens', [
    'sales' => ['sales', 'Tenant/Sales/Index'],
    'purchases' => ['purchases', 'Tenant/Purchases/Index'],
]);

test('a category added from a bill screen returns there and is offered at once', function (string $path, string $component) {
    $domain = "bill-category-{$path}.tenant-test";
    $tenant = provisionBillCategoryTenant($domain);

    $this->from("http://{$domain}/{$path}")
        ->post("http://{$domain}/item-categories", ['name' => 'Beverages', 'is_active' => true, 'quick_add' => true])
        ->assertRedirect("http://{$domain}/{$path}")
        ->assertSessionHas('status', 'Category added.');

    $this->get("http://{$domain}/{$path}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component($component)
            ->where('itemCategories', fn ($categories) => collect($categories)->contains('name', 'Beverages'))
        );

    $tenant->delete();
})->with('bill screens');

test('a user without item_categories.manage cannot quick add a category', function (string $path) {
    $domain = "bill-category-denied-{$path}.tenant-test";
    $tenant = provisionBillCategoryTenant($domain, ["{$path}.view", "{$path}.create", 'items.create']);

    $this->from("http://{$domain}/{$path}")
        ->post("http://{$domain}/item-categories", ['name' => 'Beverages', 'is_active' => true, 'quick_add' => true])
        ->assertForbidden();

    $tenant->run(function () {
        expect(ItemCategory::query()->where('name', 'Beverages')->exists())->toBeFalse();
    });

    $tenant->delete();
})->with(['sales', 'purchases']);
