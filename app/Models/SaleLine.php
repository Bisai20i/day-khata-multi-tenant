<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Models\Concerns\GuardsAgainstDeletion;
use App\Models\Scopes\BranchAccessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sale_id', 'item_id', 'item_unit_id', 'quantity', 'bonus_quantity', 'unit_conversion_factor', 'rate', 'discount', 'discount_type', 'discount_amount', 'vatable', 'line_total'])]
class SaleLine extends Model
{
    use GuardsAgainstDeletion;

    /**
     * A line of an issued sale invoice is part of that invoice and is never
     * hard-deleted either (IRD e-billing rule 6(kha)/6(ta)); it is forbidden
     * exactly when the parent Sale's own delete is (Sale::isDeletionForbidden()).
     *
     * The parent is read fresh and without BranchAccessScope, so neither a
     * stale loaded relation nor a branch-restricted user's scope can make an
     * issued parent look absent. A line whose parent row does not exist
     * (impossible while sale_lines.sale_id is a cascading foreign key) has no
     * invoice to protect and stays deletable.
     *
     * Note: Sale::retireForAmendment() removes the old lines of an edited sale
     * with a query-builder mass delete, which never fires this guard; that
     * amend behaviour is tracked separately (T-A5).
     */
    public function isDeletionForbidden(): bool
    {
        $sale = Sale::query()
            ->withoutGlobalScope(BranchAccessScope::class)
            ->whereKey($this->getRawOriginal('sale_id'))
            ->first();

        return $sale !== null && $sale->isDeletionForbidden();
    }

    public function deletionForbiddenMessage(): string
    {
        return 'This line belongs to an issued sale invoice and can never be deleted. Cancel the sale or record a sales return instead.';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => Decimal::class.':4',
            // The extra, free-of-charge quantity handed over alongside
            // `quantity` (audit section 3 "Sales", "bonus/free quantity").
            // Never priced: DocumentCalculator never sees it, only the stock
            // movement does (Sale::post()).
            'bonus_quantity' => Decimal::class.':4',
            'unit_conversion_factor' => Decimal::class.':4',
            'rate' => Decimal::class.':4',
            'discount' => Decimal::class.':2',
            'discount_amount' => Decimal::class.':2',
            'vatable' => 'boolean',
            'line_total' => Decimal::class.':2',
        ];
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * The alternate unit this line was entered in, if any - null means the
     * item's own base unit (see ItemUnit's docblock). `quantity`/`rate`
     * above are always in terms of THIS unit, not the base unit;
     * unit_conversion_factor is what was multiplied into the base-unit
     * stock movement this line generated (see Sale::post()).
     *
     * @return BelongsTo<ItemUnit, $this>
     */
    public function itemUnit(): BelongsTo
    {
        return $this->belongsTo(ItemUnit::class);
    }
}
