<?php

use App\Models\Item;
use App\Models\ItemVariety;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * A blank price adjustment on the variety form (audit fix): the column is
 * NOT NULL, so an empty field is stored as an exact '0.00' instead of
 * failing the insert/update, and an absent field on update keeps the
 * stored value.
 */

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

/**
 * @return array{0: Tenant, 1: int}
 */
function itemVarietyPriceFixture(string $domain): array
{
    $tenant = Tenant::create(['company_name' => 'Variety Price Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $itemId = null;
    $tenant->run(function () use (&$itemId) {
        User::factory()->create(['email' => 'owner@example.com']);
        $itemId = Item::factory()->create(['name' => 'T-Shirt'])->id;
    });

    test()->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    return [$tenant, $itemId];
}

test('a variety created with a blank or missing price adjustment stores 0.00', function (array $extra) {
    $domain = 'variety-price-blank-'.md5(json_encode($extra)).'.tenant-test';
    [$tenant, $itemId] = itemVarietyPriceFixture($domain);

    $this->post("http://{$domain}/item-varieties", ['item_id' => $itemId, 'name' => 'Red / Large', 'is_active' => true] + $extra)
        ->assertSessionHasNoErrors()
        ->assertRedirect("http://{$domain}/item-varieties");

    $tenant->run(fn () => expect(ItemVariety::query()->where('name', 'Red / Large')->sole()->price_adjustment)->toBe('0.00'));
})->with([
    'empty string' => [['price_adjustment' => '']],
    'null' => [['price_adjustment' => null]],
    'absent' => [[]],
]);

test('clearing a variety price adjustment on update stores 0.00, leaving it out keeps the value', function () {
    $domain = 'variety-price-update.tenant-test';
    [$tenant, $itemId] = itemVarietyPriceFixture($domain);

    $varietyId = null;
    $tenant->run(function () use ($itemId, &$varietyId) {
        $varietyId = ItemVariety::factory()->create(['item_id' => $itemId, 'name' => 'Blue', 'price_adjustment' => '12.50'])->id;
    });

    $this->put("http://{$domain}/item-varieties/{$varietyId}", ['item_id' => $itemId, 'name' => 'Blue'])
        ->assertSessionHasNoErrors();

    $tenant->run(fn () => expect(ItemVariety::findOrFail($varietyId)->price_adjustment)->toBe('12.50'));

    $this->put("http://{$domain}/item-varieties/{$varietyId}", ['item_id' => $itemId, 'name' => 'Blue', 'price_adjustment' => ''])
        ->assertSessionHasNoErrors();

    $tenant->run(fn () => expect(ItemVariety::findOrFail($varietyId)->price_adjustment)->toBe('0.00'));
});

test('a variety price adjustment with more than two decimals is still refused', function () {
    $domain = 'variety-price-decimals.tenant-test';
    [$tenant, $itemId] = itemVarietyPriceFixture($domain);

    $this->post("http://{$domain}/item-varieties", ['item_id' => $itemId, 'name' => 'Green', 'price_adjustment' => '1.234'])
        ->assertSessionHasErrors('price_adjustment');

    $tenant->run(fn () => expect(ItemVariety::query()->count())->toBe(0));
});
