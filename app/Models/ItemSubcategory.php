<?php

namespace App\Models;

use App\Models\Concerns\GuardsAgainstDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

#[Fillable(['item_category_id', 'name', 'is_active'])]
class ItemSubcategory extends Model
{
    use GuardsAgainstDeletion;
    use HasFactory;

    /**
     * The reason this subcategory cannot be deleted, or null when no item
     * carries it. `items.item_subcategory_id` is nullOnDelete, so deleting
     * one in use would silently strip it from those items (ird.md 16.10
     * T-N4 item 6). Raw query builder, so no global scope can hide an item.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        if (DB::table('items')->where('item_subcategory_id', $this->getKey())->exists()) {
            return 'This subcategory is assigned to one or more items and cannot be deleted. Mark it inactive instead.';
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This subcategory cannot be deleted.';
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
     * @return BelongsTo<ItemCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'item_category_id');
    }

    /**
     * @return HasMany<Item, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }
}
