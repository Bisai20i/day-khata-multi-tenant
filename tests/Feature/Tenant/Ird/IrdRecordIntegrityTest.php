<?php

use App\Enums\FiscalYearStatus;
use App\Listeners\LogAuthActivity;
use App\Models\ActivityLog;
use App\Models\Agent;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use App\Models\ItemUnit;
use App\Models\ItemVariety;
use App\Models\PrintLog;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SaleReturnLine;
use App\Models\SalesReturn;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Observers\ActivityLogObserver;
use App\Support\Money\InvalidAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Record integrity under IRD rules 6(kha)/6(ta)/6(ch) (ird.md 16.9a T-C1,
 * 16.11 T-L1/L2/L4/T-N4, 16.12 T-B2): issued documents and print logs are
 * never deleted, referenced master data refuses deletion, the activity log
 * keeps old values and is append-only, and a cancelled bill prints stamped.
 * None of this depends on the IRD-mode flag, so the tenant leaves it off.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-05 10:00:00');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function irdIntegrityTenant(string $domain): Tenant
{
    $tenant = Tenant::create(['company_name' => 'IRD Integrity Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
    });

    return $tenant;
}

function irdIntegrityOwner(): User
{
    return User::query()->where('email', 'owner@example.com')->firstOrFail();
}

/**
 * Posts a 1000.00 + 13% VAT bill. Call inside $tenant->run().
 *
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $line
 */
function irdIntegritySale(?Item $item = null, array $header = [], array $line = []): Sale
{
    $item ??= Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

    return Sale::post(
        $header + ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => '2026-06-05', 'payment_mode' => 'credit'],
        [$line + ['item_id' => $item->id, 'quantity' => 1, 'rate' => '1000.00', 'discount' => 0]],
        irdIntegrityOwner(),
    );
}

test('an issued sale and its lines can never be deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-sale-delete.tenant-test');

    $tenant->run(function () {
        $sale = irdIntegritySale();
        $line = SaleLine::query()->where('sale_id', $sale->id)->sole();

        expect(fn () => $sale->delete())->toThrow(LogicException::class, 'can never be deleted')
            ->and(fn () => $line->delete())->toThrow(LogicException::class, 'can never be deleted')
            ->and(fn () => Sale::destroy($sale->id))->toThrow(LogicException::class);

        // Changing the status in memory cannot unlock the delete.
        $sale->status = 'draft';
        $sale->invoice_number = null;

        expect(fn () => $sale->delete())->toThrow(LogicException::class);

        expect(Sale::query()->whereKey($sale->id)->exists())->toBeTrue()
            ->and(SaleLine::query()->whereKey($line->id)->exists())->toBeTrue();
    });
});

test('a cancelled sale and a posted credit note can never be deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-return-delete.tenant-test');

    $tenant->run(function () {
        $returned = irdIntegritySale();
        $creditNote = SalesReturn::post(
            ['sale_id' => $returned->id, 'date' => '2026-06-05', 'reason' => 'Damaged'],
            [['sale_line_id' => $returned->lines()->value('id'), 'quantity' => '1']],
            irdIntegrityOwner(),
        );

        $cancelled = irdIntegritySale();
        $cancelled->cancel(irdIntegrityOwner(), 'Entered twice');

        expect(fn () => $creditNote->delete())->toThrow(LogicException::class, 'can never be deleted')
            ->and(fn () => $cancelled->fresh()->delete())->toThrow(LogicException::class, 'can never be deleted');

        expect(SalesReturn::query()->whereKey($creditNote->id)->exists())->toBeTrue()
            ->and(Sale::query()->whereKey($cancelled->id)->value('status'))->toBe('cancelled');
    });
});

test('print log rows are append-only: they can be added but never updated or deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-print-log.tenant-test');

    $tenant->run(function () {
        $sale = irdIntegritySale();

        expect(PrintLog::record($sale, irdIntegrityOwner()))->toBe(1)
            ->and(PrintLog::record($sale, irdIntegrityOwner()))->toBe(2);

        $log = PrintLog::query()->where('copy_number', 1)->sole();

        expect(fn () => $log->update(['copy_number' => 5]))->toThrow(LogicException::class, 'append-only')
            ->and(fn () => $log->delete())->toThrow(LogicException::class, 'append-only');

        expect(PrintLog::query()->count())->toBe(2)
            ->and(PrintLog::query()->whereKey($log->id)->value('copy_number'))->toBe(1)
            ->and(PrintLog::copiesPrinted($sale))->toBe(2);
    });
});

test('an item, its unit, the customer, the agent and the store on an issued bill refuse deletion', function () {
    $tenant = irdIntegrityTenant('ird-integrity-masters-sale.tenant-test');

    $tenant->run(function () {
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);
        $unit = ItemUnit::factory()->create(['item_id' => $item->id, 'name' => 'Box', 'conversion_factor' => 10]);
        $agent = Agent::factory()->create();
        $sale = irdIntegritySale($item, ['agent_id' => $agent->id], ['item_unit_id' => $unit->id, 'rate' => '100.00']);

        $customer = Customer::query()->findOrFail($sale->customer_id);
        $store = Store::query()->findOrFail($sale->store_id);

        $item = $item->fresh();
        $unit = $unit->fresh();

        foreach ([$item, $unit, $customer, $agent, $store] as $model) {
            expect($model->deletionBlocker())->toBeString()
                ->and(fn () => $model->delete())->toThrow(LogicException::class, $model->deletionBlocker());
        }

        expect(Item::query()->whereKey($item->id)->exists())->toBeTrue()
            ->and(ItemUnit::query()->whereKey($unit->id)->exists())->toBeTrue()
            ->and(Customer::query()->whereKey($customer->id)->exists())->toBeTrue()
            ->and(Agent::query()->whereKey($agent->id)->exists())->toBeTrue()
            ->and(Store::query()->whereKey($store->id)->exists())->toBeTrue()
            ->and(Sale::query()->whereKey($sale->id)->value('agent_id'))->toBe($agent->id);
    });
});

test('a supplier on a purchase bill refuses deletion', function () {
    $tenant = irdIntegrityTenant('ird-integrity-masters-supplier.tenant-test');

    $tenant->run(function () {
        $supplier = Supplier::factory()->create();
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

        Purchase::post(
            ['supplier_id' => $supplier->id, 'date' => '2026-06-05', 'payment_mode' => 'cash'],
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => '200.00', 'discount' => 0]],
            irdIntegrityOwner(),
        );

        expect($supplier->deletionBlocker())->toContain('cannot be deleted')
            ->and(fn () => $supplier->delete())->toThrow(LogicException::class);

        expect(Supplier::query()->whereKey($supplier->id)->exists())->toBeTrue();
    });
});

test('unused master records have no deletion blocker and can still be deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-masters-unused.tenant-test');

    $tenant->run(function () {
        $item = Item::factory()->create(['is_stockable' => false]);
        $unit = ItemUnit::factory()->create(['item_id' => $item->id, 'name' => 'Pack', 'conversion_factor' => 6]);
        $agent = Agent::factory()->create();
        $store = Store::factory()->create();

        foreach ([$unit, $item, $agent, $store] as $model) {
            expect($model->deletionBlocker())->toBeNull();

            $model->delete();

            expect($model::query()->whereKey($model->getKey())->exists())->toBeFalse();
        }
    });
});

test('an update logs the new values in changes and the previous values in old_values', function () {
    $tenant = irdIntegrityTenant('ird-integrity-log-update.tenant-test');

    $tenant->run(function () {
        $brand = Brand::factory()->create(['name' => 'Old Brand Name']);

        $brand->update(['name' => 'New Brand Name']);

        $log = ActivityLog::query()
            ->where('subject_type', $brand->getMorphClass())
            ->where('subject_id', $brand->id)
            ->where('action', 'updated')
            ->sole();

        expect($log->changes)->toBe(['name' => 'New Brand Name'])
            ->and($log->old_values)->toBe(['name' => 'Old Brand Name']);
    });
});

test('an item purchase rate change is logged with both values redacted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-log-redact.tenant-test');

    $tenant->run(function () {
        $item = Item::factory()->create(['name' => 'Rice', 'purchase_rate' => '100.00', 'is_stockable' => false]);

        $item->update(['purchase_rate' => '150.00', 'name' => 'Basmati Rice']);

        $log = ActivityLog::query()
            ->where('subject_type', $item->getMorphClass())
            ->where('subject_id', $item->id)
            ->where('action', 'updated')
            ->sole();

        expect($log->changes['purchase_rate'])->toBe(ActivityLogObserver::REDACTED)
            ->and($log->old_values['purchase_rate'])->toBe(ActivityLogObserver::REDACTED)
            ->and($log->changes['name'])->toBe('Basmati Rice')
            ->and($log->old_values['name'])->toBe('Rice');
    });
});

test('a delete logs a snapshot of the removed row in old_values', function () {
    $tenant = irdIntegrityTenant('ird-integrity-log-delete.tenant-test');

    $tenant->run(function () {
        $brand = Brand::factory()->create(['name' => 'Gone Brand']);
        $brandId = $brand->id;

        $brand->delete();

        $log = ActivityLog::query()
            ->where('subject_type', $brand->getMorphClass())
            ->where('subject_id', $brandId)
            ->where('action', 'deleted')
            ->sole();

        expect($log->changes)->toBeNull()
            ->and($log->old_values['id'])->toBe($brandId)
            ->and($log->old_values['name'])->toBe('Gone Brand')
            ->and($log->old_values)->not->toHaveKey('created_at');
    });
});

test('an amended bill keeps its previous figures in the edited log row', function () {

    $tenant = irdIntegrityTenant('ird-integrity-log-amend.tenant-test');

    $tenant->run(function () {
        $sale = irdIntegritySale();

        $sale->amend(
            ['customer_id' => $sale->customer_id, 'invoice_type' => 'full', 'date' => '2026-06-05', 'payment_mode' => 'credit'],
            [['item_id' => $sale->lines()->value('item_id'), 'quantity' => 1, 'rate' => '1200.00', 'discount' => 0]],
            irdIntegrityOwner(),
        );

        $log = ActivityLog::query()
            ->where('subject_type', $sale->getMorphClass())
            ->where('subject_id', $sale->id)
            ->where('action', 'edited')
            ->sole();

        expect($log->changes['before']['taxable_amount'])->toBe('1000.00')
            ->and($log->changes['before']['vat_amount'])->toBe('130.00')
            ->and($sale->fresh()->total)->toBe('1356.00');
    });
});

test('activity log rows are append-only', function () {
    $tenant = irdIntegrityTenant('ird-integrity-log-append-only.tenant-test');

    $tenant->run(function () {
        $brand = Brand::factory()->create(['name' => 'Logged Brand']);
        $log = ActivityLog::query()->where('subject_id', $brand->id)->where('subject_type', $brand->getMorphClass())->sole();

        expect(fn () => $log->update(['description' => 'tampered']))->toThrow(LogicException::class, 'append-only')
            ->and(fn () => $log->delete())->toThrow(LogicException::class, 'append-only');

        expect(ActivityLog::query()->whereKey($log->id)->value('description'))->not->toBe('tampered')
            ->and(ActivityLog::query()->whereKey($log->id)->exists())->toBeTrue();
    });
});

test('only a cancelled bill carries the CANCELLED stamp with its date and reason', function () {

    $tenant = irdIntegrityTenant('ird-integrity-watermark.tenant-test');

    $tenant->run(function () {
        $posted = irdIntegritySale();
        $cancelled = irdIntegritySale();
        $cancelled->cancel(irdIntegrityOwner(), 'Duplicate bill entered');

        $render = fn (Sale $sale, array $extra = []) => view('pdf.partials.cancelled-watermark', ['sale' => $sale->fresh()] + $extra)->render();

        expect($render($cancelled))->toContain('CANCELLED')
            ->toContain('Cancelled on 2026-06-05')
            ->toContain('Duplicate bill entered')
            ->and($render($posted))->not->toContain('CANCELLED')
            ->and($render($cancelled, ['showCancelledStamp' => false]))->not->toContain('CANCELLED')
            ->and($render($cancelled, ['isEstimate' => true]))->not->toContain('CANCELLED');
    });
});

test('a line of a posted credit note can never be deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-return-line-delete.tenant-test');

    $tenant->run(function () {
        $sale = irdIntegritySale();
        $creditNote = SalesReturn::post(
            ['sale_id' => $sale->id, 'date' => '2026-06-05', 'reason' => 'Damaged'],
            [['sale_line_id' => $sale->lines()->value('id'), 'quantity' => '1']],
            irdIntegrityOwner(),
        );
        $line = SaleReturnLine::query()->where('sales_return_id', $creditNote->id)->sole();

        expect($line->isDeletionForbidden())->toBeTrue()
            ->and(fn () => $line->delete())->toThrow(LogicException::class, 'can never be deleted')
            ->and(fn () => SaleReturnLine::destroy($line->id))->toThrow(LogicException::class);

        // Pointing the line at another parent in memory cannot unlock it.
        $line->sales_return_id = 999999;

        expect(fn () => $line->delete())->toThrow(LogicException::class);

        expect(SaleReturnLine::query()->whereKey($line->id)->exists())->toBeTrue();
    });
});

test('a brand, category and subcategory used by an item refuse deletion', function () {
    $tenant = irdIntegrityTenant('ird-integrity-item-masters-used.tenant-test');

    $tenant->run(function () {
        $brand = Brand::factory()->create();
        $subcategory = ItemSubcategory::factory()->create();
        $category = ItemCategory::query()->findOrFail($subcategory->item_category_id);
        $item = Item::factory()->create([
            'brand_id' => $brand->id,
            'item_category_id' => $category->id,
            'item_subcategory_id' => $subcategory->id,
            'is_stockable' => false,
        ]);

        foreach ([$brand, $category, $subcategory] as $model) {
            expect($model->deletionBlocker())->toContain('cannot be deleted')
                ->and(fn () => $model->delete())->toThrow(LogicException::class, $model->deletionBlocker());
        }

        expect(Item::query()->findOrFail($item->id)->brand_id)->toBe($brand->id)
            ->and(Item::query()->findOrFail($item->id)->item_subcategory_id)->toBe($subcategory->id);
    });
});

test('a category with only a subcategory refuses deletion', function () {
    $tenant = irdIntegrityTenant('ird-integrity-category-subcategory.tenant-test');

    $tenant->run(function () {
        $subcategory = ItemSubcategory::factory()->create();
        $category = ItemCategory::query()->findOrFail($subcategory->item_category_id);

        expect($category->deletionBlocker())->toContain('subcategories')
            ->and(fn () => $category->delete())->toThrow(LogicException::class);

        expect(ItemCategory::query()->whereKey($category->id)->exists())->toBeTrue();
    });
});

test('an unused brand, category, subcategory and variety can still be deleted', function () {
    $tenant = irdIntegrityTenant('ird-integrity-item-masters-unused.tenant-test');

    $tenant->run(function () {
        $brand = Brand::factory()->create();
        $subcategory = ItemSubcategory::factory()->create();
        $category = ItemCategory::query()->findOrFail($subcategory->item_category_id);
        $variety = ItemVariety::factory()->create();

        foreach ([$brand, $variety, $subcategory, $category] as $model) {
            expect($model->deletionBlocker())->toBeNull();

            $model->delete();

            expect($model::query()->whereKey($model->getKey())->exists())->toBeFalse();
        }
    });
});

test('deleting a category in use over HTTP comes back as a validation error the list can toast', function () {
    $domain = 'ird-integrity-category-http.tenant-test';
    $tenant = irdIntegrityTenant($domain);

    $categoryId = $tenant->run(function () {
        $item = Item::factory()->create(['is_stockable' => false]);

        return $item->item_category_id;
    });

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $this->delete("http://{$domain}/item-categories/{$categoryId}")
        ->assertSessionHasErrors('category');

    $tenant->run(function () use ($categoryId) {
        expect(ItemCategory::query()->whereKey($categoryId)->exists())->toBeTrue();
    });
});

test('agent commission and variety price adjustment read back as exact two-decimal strings', function () {
    $tenant = irdIntegrityTenant('ird-integrity-decimal-casts.tenant-test');

    $tenant->run(function () {
        $agent = Agent::factory()->create(['commission_rate' => '7.5']);
        $variety = ItemVariety::factory()->create(['price_adjustment' => '-10']);

        expect($agent->fresh()->commission_rate)->toBe('7.50')
            ->and($variety->fresh()->price_adjustment)->toBe('-10.00')
            ->and(fn () => $agent->update(['commission_rate' => '7.555']))->toThrow(InvalidAmount::class);
    });
});

test('activity written during a platform-admin impersonation session is labelled as such', function () {
    $domain = 'ird-integrity-impersonation-label.tenant-test';
    $tenant = irdIntegrityTenant($domain);
    $owner = $tenant->run(fn () => irdIntegrityOwner());

    // An ordinary session first: the session store keeps attributes between
    // test requests, so the impersonation flag must come second.
    $this->actingAs($owner, 'web')
        ->post("http://{$domain}/brands", ['name' => 'Ordinary Brand', 'is_active' => true])
        ->assertRedirect();

    $this->actingAs($owner, 'web')
        ->withSession([LogAuthActivity::IMPERSONATED_SESSION_KEY => true])
        ->post("http://{$domain}/brands", ['name' => 'Impersonated Brand', 'is_active' => true])
        ->assertRedirect();

    $tenant->run(function () use ($owner) {
        $sourceFor = fn (string $name): ?string => ActivityLog::query()
            ->where('subject_type', (new Brand)->getMorphClass())
            ->where('subject_id', Brand::query()->where('name', $name)->value('id'))
            ->where('action', 'created')
            ->value('source');

        expect($sourceFor('Ordinary Brand'))->toBe('http')
            ->and($sourceFor('Impersonated Brand'))->toBe(ActivityLog::SOURCE_IMPERSONATION);

        // The actor stays the impersonated user; only the source says who was really there.
        expect(ActivityLog::query()->where('source', ActivityLog::SOURCE_IMPERSONATION)->value('user_id'))->toBe($owner->id);
    });
});

test('a print opened from the POS checkout is logged as a pos print, any other as pdf', function () {
    $domain = 'ird-integrity-pos-print.tenant-test';
    $tenant = irdIntegrityTenant($domain);

    [$posSaleId, $deskSaleId, $spoofSaleId] = $tenant->run(fn () => [irdIntegritySale()->id, irdIntegritySale()->id, irdIntegritySale()->id]);

    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $this->get("http://{$domain}/sales/{$posSaleId}/print?via=pos")->assertOk();
    $this->get("http://{$domain}/sales/{$deskSaleId}/print")->assertOk();
    $this->get("http://{$domain}/sales/{$spoofSaleId}/print?via=somewhere")->assertOk();

    $tenant->run(function () use ($posSaleId, $deskSaleId, $spoofSaleId) {
        $methodFor = fn (int $saleId): ?string => PrintLog::query()
            ->where('printable_type', (new Sale)->getMorphClass())
            ->where('printable_id', $saleId)
            ->value('method');

        expect($methodFor($posSaleId))->toBe('pos')
            ->and($methodFor($deskSaleId))->toBe('pdf')
            ->and($methodFor($spoofSaleId))->toBe('pdf');
    });
});
