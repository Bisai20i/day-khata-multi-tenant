<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Models\Concerns\GuardsAgainstDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A display/pricing sub-record under an Item (e.g. "Red / Large"). Deliberately
 * NOT a separate stock-tracked entity - stock movements stay scoped to the
 * parent Item only, see Item::recordStockMovement(). price_adjustment is
 * added to/subtracted from the parent item's rate for this specific variant.
 */
#[Fillable(['item_id', 'name', 'sku_suffix', 'price_adjustment', 'is_active'])]
class ItemVariety extends Model
{
    use GuardsAgainstDeletion;
    use HasFactory;

    /**
     * The reason this variety cannot be deleted, or null when nothing
     * references it. Today no document line records a variety (stock and
     * documents are scoped to the parent Item, see the class docblock), so
     * this always returns null; it exists so a variety joins the same
     * delete contract as the other item masters (ird.md 16.10 T-N4 item 6)
     * and a future `item_variety_id` reference is a one-line addition here.
     * The parent Item already refuses deletion while it has varieties
     * (Item::REFERENCES).
     */
    public function deletionBlocker(): ?string
    {
        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This variety cannot be deleted.';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_adjustment' => Decimal::class.':2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
