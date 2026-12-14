<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Models\Concerns\GuardsAgainstDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An alternate unit an item can be bought/sold in - e.g. an item whose base
 * `unit` is "pcs" might also be sold by the "Box" (conversion_factor 12).
 * Purely additive: an item with zero rows here behaves exactly as before
 * this model existed (see Item::currentStock(), Sale::post(), Purchase::
 * post(), which all treat a missing item_unit_id as the base unit with an
 * implicit conversion factor of 1 - no base-unit ItemUnit row is ever
 * required or created).
 *
 * purchase_rate/sale_rate/mrp are nullable overrides for this specific unit
 * - null falls back to the parent Item's own purchase_rate/sale_rate at the
 * UI layer (see Sales/Purchases Create.vue); Sale::post()/Purchase::post()
 * never read them directly, since the entered line `rate` is always what's
 * actually posted (only the stock-quantity side is unit-aware, per the
 * "money math stays in the entered unit/rate" design decision - see this
 * model's sibling docs in Sale::post()/Purchase::post()).
 *
 * `barcode` (added later, audit section 3 "Purchase") is this specific
 * unit's own scannable code - e.g. a "Box of 12" prints and scans a
 * different barcode than a single piece. Nullable and unique; scanning it
 * on a document form selects both the item and this unit.
 */
#[Fillable(['item_id', 'name', 'barcode', 'conversion_factor', 'purchase_rate', 'sale_rate', 'mrp', 'is_active'])]
class ItemUnit extends Model
{
    use GuardsAgainstDeletion;
    use HasFactory;

    /**
     * Every table whose rows point at an item unit through `item_unit_id`.
     * Most of these FKs are nullOnDelete, so without this guard deleting a
     * unit would silently blank the unit on issued/posted lines (IRD rule
     * 6(kha)/6(ta): a master referenced by a document must never go away).
     * Keys are table names, values the human label used in the message.
     *
     * @var array<string, string>
     */
    public const REFERENCES = [
        'sale_lines' => 'sales',
        'purchase_lines' => 'purchases',
        'sale_return_lines' => 'sales returns',
        'purchase_return_lines' => 'purchase returns',
        'stock_adjustment_lines' => 'stock adjustments',
        'material_issue_items' => 'material issues',
    ];

    /**
     * The reason this unit cannot be deleted right now, or null when no
     * document line has ever used it. Runs on the raw query builder, so no
     * branch (or any other) global scope can hide another branch's lines;
     * any line counts - draft, posted or cancelled.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        $table = self::firstReferencingTable([$this->getKey()]);

        if ($table === null) {
            return null;
        }

        return 'This unit is used on '.self::REFERENCES[$table].' documents and cannot be deleted. Mark it inactive instead.';
    }

    /**
     * The first table in REFERENCES holding a line for any of the given
     * unit ids, or null when none does. Shared with Item::deletionBlocker(),
     * since deleting an item cascades to its units at the database level.
     *
     * @param  array<int, int|string>  $unitIds
     */
    public static function firstReferencingTable(array $unitIds): ?string
    {
        if ($unitIds === []) {
            return null;
        }

        $schema = DB::getSchemaBuilder();

        foreach (array_keys(self::REFERENCES) as $table) {
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'item_unit_id')) {
                continue;
            }

            if (DB::table($table)->whereIn('item_unit_id', $unitIds)->exists()) {
                return $table;
            }
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This unit is used on documents and cannot be deleted. Mark it inactive instead.';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'conversion_factor' => Decimal::class.':4',
            'purchase_rate' => Decimal::class.':4',
            'sale_rate' => Decimal::class.':4',
            'mrp' => Decimal::class.':4',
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
