<?php

namespace App\Models;

use App\Models\Concerns\GuardsAgainstDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Item brand/manufacturer master data - see BrandController's docblock for
 * the legacy gap this fills (day_khata's misleadingly-named
 * CompanyController, labelled "Add Item Brand" in its own UI). Tags
 * Item.brand_id and drives BrandWiseReportController's stock-by-brand
 * report, the same way ItemCategory tags Item.item_category_id and drives
 * CategoryWiseReportController. Entirely unrelated to CompanySetting, which
 * is the tenant's own business profile, not item master data.
 */
#[Fillable(['name', 'logo_path', 'is_active'])]
class Brand extends Model
{
    use GuardsAgainstDeletion;
    use HasFactory;

    /**
     * The reason this brand cannot be deleted, or null when no item carries
     * it. `items.brand_id` is nullOnDelete, so deleting a brand in use would
     * silently strip it from those items and the brand-wise stock report
     * (ird.md 16.10 T-N4 item 6). Runs on the raw query builder so no global
     * scope can hide an item.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        if (DB::table('items')->where('brand_id', $this->getKey())->exists()) {
            return 'This brand is assigned to one or more items and cannot be deleted. Mark it inactive instead.';
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This brand cannot be deleted.';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Item, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }
}
