<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Http\Controllers\Controller;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class ItemSubcategoryController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Tenant/Inventory/ItemSubcategories/Index', [
            'categories' => ItemCategory::query()->orderBy('name')->get(['id', 'name']),
            'subcategories' => ItemSubcategory::query()->with('category:id,name')->orderBy('name')->get(),
        ]);
    }

    /**
     * A `quick_add` request comes from another page's form (the "+ New
     * subcategory" shortcut on the item form), so it returns there instead of
     * landing on the subcategories list.
     */
    public function store(Request $request): RedirectResponse
    {
        ItemSubcategory::create($this->validated($request));

        $redirect = $request->boolean('quick_add') ? back() : redirect()->route('tenant.item-subcategories.index');

        return $redirect->with('status', 'Subcategory added.');
    }

    public function update(Request $request, ItemSubcategory $itemSubcategory): RedirectResponse
    {
        $itemSubcategory->update($this->validated($request, $itemSubcategory));

        return redirect()->route('tenant.item-subcategories.index')->with('status', 'Subcategory updated.');
    }

    public function destroy(ItemSubcategory $itemSubcategory): RedirectResponse
    {
        // A subcategory still in use is refused (IRD 6(kha)/6(ta), ird.md 16.10 T-N4
        // item 6). Checked under a row lock; the model's GuardsAgainstDeletion
        // hook is the backstop. Both surface as a validation error the list
        // page toasts.
        DB::transaction(function () use ($itemSubcategory): void {
            $locked = ItemSubcategory::query()->whereKey($itemSubcategory->getKey())->lockForUpdate()->firstOrFail();

            if ($blocker = $locked->deletionBlocker()) {
                throw ValidationException::withMessages(['subcategory' => $blocker]);
            }

            try {
                $locked->delete();
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['subcategory' => $exception->getMessage()]);
            }
        });

        return redirect()->route('tenant.item-subcategories.index')->with('status', 'Subcategory deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ItemSubcategory $itemSubcategory = null): array
    {
        return $request->validate([
            'item_category_id' => ['required', 'exists:item_categories,id'],
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('item_subcategories')->where('item_category_id', $request->item_category_id)->ignore($itemSubcategory),
            ],
            'is_active' => ['boolean'],
        ]);
    }
}
