<?php

namespace App\Models;

use App\Models\Concerns\GuardsAgainstDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'is_active'])]
class ItemCategory extends Model
{
    use GuardsAgainstDeletion;
    use HasFactory;

    /**
     * The reason this category cannot be deleted, or null when nothing uses
     * it. Both `items.item_category_id` and `item_subcategories.item_category_id`
     * are restrictOnDelete, so a delete in use used to surface as a raw SQL
     * error; this names the reason up front instead (ird.md 16.10 T-N4
     * item 6). Raw query builder, so no global scope can hide a row.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        if (DB::table('items')->where('item_category_id', $this->getKey())->exists()) {
            return 'This category is assigned to one or more items and cannot be deleted. Mark it inactive instead.';
        }

        if (DB::table('item_subcategories')->where('item_category_id', $this->getKey())->exists()) {
            return 'This category has subcategories and cannot be deleted. Delete or move its subcategories first, or mark it inactive.';
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This category cannot be deleted.';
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
     * @return HasMany<ItemSubcategory, $this>
     */
    public function subcategories(): HasMany
    {
        return $this->hasMany(ItemSubcategory::class);
    }

    /**
     * @return HasMany<Item, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }
}
