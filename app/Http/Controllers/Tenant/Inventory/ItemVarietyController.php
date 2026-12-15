<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ItemVariety;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class ItemVarietyController extends Controller
{
    /**
     * What a blank price adjustment is stored as: the exact decimal zero.
     */
    private const NO_PRICE_ADJUSTMENT = '0.00';

    public function index(): Response
    {
        return Inertia::render('Tenant/Inventory/ItemVarieties/Index', [
            'varieties' => ItemVariety::query()->with('item:id,name')->orderBy('name')->get(),
            'items' => Item::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        ItemVariety::create($this->validated($request) + ['price_adjustment' => self::NO_PRICE_ADJUSTMENT]);

        return redirect()->route('tenant.item-varieties.index')->with('status', 'Variety added.');
    }

    public function update(Request $request, ItemVariety $itemVariety): RedirectResponse
    {
        $itemVariety->update($this->validated($request));

        return redirect()->route('tenant.item-varieties.index')->with('status', 'Variety updated.');
    }

    public function destroy(ItemVariety $itemVariety): RedirectResponse
    {
        // A variety still in use is refused (IRD 6(kha)/6(ta), ird.md 16.10 T-N4
        // item 6). Checked under a row lock; the model's GuardsAgainstDeletion
        // hook is the backstop. Both surface as a validation error the list
        // page toasts.
        DB::transaction(function () use ($itemVariety): void {
            $locked = ItemVariety::query()->whereKey($itemVariety->getKey())->lockForUpdate()->firstOrFail();

            if ($blocker = $locked->deletionBlocker()) {
                throw ValidationException::withMessages(['variety' => $blocker]);
            }

            try {
                $locked->delete();
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['variety' => $exception->getMessage()]);
            }
        });

        return redirect()->route('tenant.item-varieties.index')->with('status', 'Variety deleted.');
    }

    /**
     * `price_adjustment` is optional on the form: a cleared field arrives as
     * null (ConvertEmptyStringsToNull) and the column is NOT NULL, so a blank
     * means "no adjustment" and is stored as an exact '0.00'. On update an
     * absent key leaves the stored value alone; on create store() fills it.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'item_id' => ['required', 'exists:items,id'],
            'name' => ['required', 'string', 'max:255'],
            'sku_suffix' => ['nullable', 'string', 'max:100'],
            'price_adjustment' => ['nullable', 'numeric', 'decimal:0,2'],
            'is_active' => ['boolean'],
        ]);

        if (array_key_exists('price_adjustment', $data) && $data['price_adjustment'] === null) {
            $data['price_adjustment'] = self::NO_PRICE_ADJUSTMENT;
        }

        return $data;
    }
}
