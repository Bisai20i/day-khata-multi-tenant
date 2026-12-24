<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Enums\InventoryClass;
use App\Exports\ItemListExport;
use App\Exports\Samples\ItemSampleExport;
use App\Http\Controllers\Concerns\ImportsCsv;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Brand;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use App\Models\ItemUnit;
use App\Support\Branches\ActiveBranchSelection;
use App\Support\Branches\BranchAccounts;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchStockDisplay;
use App\Support\Money\Quantity;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ItemController extends Controller
{
    use ImportsCsv;

    /**
     * The 'public' disk is never made tenant-aware (see config/tenancy.php's
     * bootstrappers docblock - FilesystemTenancyBootstrapper is deliberately
     * disabled), so every tenant shares the same physical storage/app/public
     * root. Item images are namespaced under items/{tenant_id}/ manually to
     * avoid collisions between tenants, mirroring BackupController's own
     * storagePath() convention for the same reason.
     */
    private const IMAGE_DISK = 'public';

    /**
     * Memoised because both the page render and the validation rule ask for
     * the same list within one request.
     *
     * @var SupportCollection<int, array{id: int, code: ?string, name: string, label: string}>|null
     */
    private ?SupportCollection $postingAccounts = null;

    /**
     * Columns of the bulk-import template, in the order they're written to
     * the downloadable CSV. Also doubles as the set of fields read back out
     * of an uploaded file's header row (see ImportsCsv::parseCsvRows).
     * category/subcategory are matched by name (case-insensitive), not id -
     * a spreadsheet-friendly CSV can't reasonably expect the operator to
     * know internal ids. Image upload isn't supported via CSV (matches
     * Customer/Supplier import, neither of which supports bulk file
     * attachments either) - add one afterwards through the regular edit form.
     * `inventory_class` is optional (blank = Trading), so an older template
     * without the column still imports exactly as before.
     *
     * @var list<string>
     */
    private const IMPORT_COLUMNS = [
        'name', 'category', 'subcategory', 'unit', 'hs_code', 'barcode',
        'min_stock', 'purchase_rate', 'sale_rate', 'is_vatable', 'is_stockable',
        'posting_account', 'inventory_class',
    ];

    public function index(Request $request): Response
    {
        $items = Item::query()
            ->with(['category:id,name', 'subcategory:id,name', 'brand:id,name', 'account:id,code,name', 'units' => fn ($q) => $q->orderBy('name')])
            // Drives the locked class select (MC1): any movement at all,
            // cancelled ones included, fixes the item's inventory class.
            ->withExists('stockMovements as has_stock_movements')
            ->latest()
            ->get();

        // Branches (BR22 C1): the stores the actor may see and the switcher
        // covers; every store when not multi-branch (parity).
        $stockDisplay = BranchStockDisplay::fromRequest($request);
        $stock = Item::currentStockByItem($items->modelKeys(), $stockDisplay->storeIds());

        return Inertia::render('Tenant/Inventory/Items/Index', [
            'categories' => ItemCategory::query()->orderBy('name')->get(['id', 'name']),
            'subcategories' => ItemSubcategory::query()->orderBy('name')->get(['id', 'item_category_id', 'name']),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'items' => $items,
            // Exact decimal strings, never numbers: the page formats them
            // with money.js and never does arithmetic on them. Also what the
            // "can this item be deactivated" hint reads.
            'stockByItem' => $items->mapWithKeys(fn (Item $item) => [
                $item->id => (string) ($stock[$item->id] ?? '0.0000'),
            ]),
            // What the figures cover ('all'|'branch'|'branches'), null when
            // not multi-branch so the column keeps its plain label.
            'stockScope' => $stockDisplay->scope(),
            'postingAccounts' => $this->postingAccountOptions()->values(),
            'inventoryClasses' => collect(InventoryClass::cases())->map(fn (InventoryClass $class) => [
                'value' => $class->value,
                'label' => $class->label(),
            ])->values(),
        ]);
    }

    /**
     * Excel of the item list, same stock figures as index() (the switcher's
     * stores), with the stock scope spelled out in a preamble line. Follows
     * the page's current view: `tab` (active|inactive) and `search`, matched
     * on the same fields the page's client-side search uses.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $tab = $request->query('tab') === 'inactive' ? 'inactive' : 'active';
        $term = trim((string) $request->query('search', ''));
        // '!' as the LIKE escape character: SQLite has no default escape, MySQL's '\' differs.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $items = Item::query()
            ->with(['category:id,name', 'subcategory:id,name', 'brand:id,name'])
            ->where('is_active', $tab === 'active')
            ->when($term !== '', fn ($query) => $query->where(function ($query) use ($like): void {
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("barcode LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("hs_code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("description LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('category', fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('subcategory', fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('brand', fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like]));
            }))
            ->orderBy('name')
            ->get();

        $stockDisplay = BranchStockDisplay::fromRequest($request);
        $stock = Item::currentStockByItem($items->modelKeys(), $stockDisplay->storeIds());

        $rows = $items->map(fn (Item $item): array => [
            'name' => $item->name,
            'category' => $item->category?->name,
            'subcategory' => $item->subcategory?->name,
            'brand' => $item->brand?->name,
            'unit' => $item->unit,
            'barcode' => $item->barcode,
            'hs_code' => $item->hs_code,
            'stock' => (string) ($stock[$item->id] ?? '0.0000'),
            'min_stock' => (string) ($item->min_stock ?? '0'),
            'purchase_rate' => (string) ($item->purchase_rate ?? '0'),
            'sale_rate' => (string) ($item->sale_rate ?? '0'),
            'mrp' => (string) ($item->mrp ?? '0'),
            'is_vatable' => (bool) $item->is_vatable,
            'is_stockable' => (bool) $item->is_stockable,
            'inventory_class' => $item->inventory_class?->label() ?? InventoryClass::Trading->label(),
            'is_active' => (bool) $item->is_active,
        ])->values()->all();

        $scopeLabel = match ($stockDisplay->scope()) {
            'all' => 'Stock covers all branches',
            'branch' => 'Stock covers this branch only',
            'branches' => 'Stock covers your branches only',
            default => null,
        };

        return Excel::download(new ItemListExport($rows, $scopeLabel), 'items.xlsx');
    }

    /**
     * A `quick_add` request comes from the "+ New item" shortcut on the Sales
     * and Purchase forms, so it returns there - the open bill keeps its state
     * and the reloaded `items` prop already holds the new row - instead of
     * landing on the Items page. The name is in the flash so two quick-adds
     * in a row still each change it (pages toast on change).
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        if ($request->hasFile('image')) {
            $data['image_path'] = $this->storeImage($request->file('image'));
        }

        $item = Item::create($data);

        if ($request->boolean('quick_add')) {
            return back()->with('status', "Item \"{$item->name}\" added.");
        }

        return redirect()->route('tenant.items.index')->with('status', 'Item added.');
    }

    /**
     * The class-change check runs again here under a row lock on the item:
     * every stock posting locks its items (Item::lockForStockOut()) before it
     * writes a movement, so a purchase saved at the same moment either lands
     * before this check sees it or waits until the new class is committed.
     */
    public function update(Request $request, Item $item): RedirectResponse
    {
        $data = $this->validated($request, $item);

        DB::transaction(function () use ($request, $item, &$data): void {
            $locked = Item::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            $this->assertClassChangeAllowed($locked, $data['inventory_class'] ?? null);

            if ($request->hasFile('image')) {
                $this->deleteImage($item->image_path);
                $data['image_path'] = $this->storeImage($request->file('image'));
            }

            $item->update($data);
        });

        return redirect()->route('tenant.items.index')->with('status', 'Item updated.');
    }

    /**
     * Deleting an item that any document has ever referenced hits a
     * restrictOnDelete foreign key. That used to surface as a raw SQL
     * exception page (audit P3, "friendly FK error on delete"); here it
     * comes back as a field error explaining why, and the image is only
     * removed once the row has actually gone.
     *
     * IRD rule 6(kha)/6(ta): Item::deletionBlocker() is checked first, inside
     * the delete transaction with the item and its units row-locked, so a
     * document line cannot be written against them between the check and
     * the delete. The model's GuardsAgainstDeletion LogicException and the
     * FK QueryException remain as fallbacks.
     */
    public function destroy(Item $item): RedirectResponse
    {
        $imagePath = $item->image_path;

        try {
            $blocker = DB::transaction(function () use ($item): ?string {
                $locked = Item::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
                ItemUnit::query()->where('item_id', $locked->getKey())->lockForUpdate()->get(['id']);

                if ($blocker = $locked->deletionBlocker()) {
                    return $blocker;
                }

                $locked->delete();

                return null;
            });
        } catch (LogicException $exception) {
            return back()->withErrors(['item' => $exception->getMessage()]);
        } catch (QueryException) {
            return back()->withErrors([
                'item' => "\"{$item->name}\" is used by a bill, a stock movement or another record, so it cannot be deleted. Mark it inactive instead.",
            ]);
        }

        if ($blocker !== null) {
            return back()->withErrors(['item' => "\"{$item->name}\": {$blocker}"]);
        }

        $this->deleteImage($imagePath);

        return redirect()->route('tenant.items.index')->with('status', 'Item deleted.');
    }

    /**
     * Flip an item between active and inactive. Inactive items are hidden from
     * sales, purchase, and stock entry forms. Marking an item inactive requires
     * its closing stock on hand to be zero so inventory cannot be orphaned.
     */
    public function toggleActive(Request $request, Item $item): RedirectResponse
    {
        if ($item->is_active) {
            $onHand = $item->currentStock();

            if (! $onHand->isZero()) {
                return back()->withErrors([
                    'item' => $this->stillStockedMessage($request, $item, $onHand),
                ]);
            }

            $item->update(['is_active' => false]);

            return back()->with('status', "\"{$item->name}\" marked as inactive.");
        }

        $item->update(['is_active' => true]);

        return back()->with('status', "\"{$item->name}\" reactivated successfully.");
    }

    /**
     * Nested under an item's own edit screen (Items/Index.vue's "Units"
     * panel) rather than a separate top-level resource - mirrors how
     * ItemVarietyController manages ItemVariety, except varieties get their
     * own flat top-level page while units are simple enough to live inline
     * on the Items list. See ItemUnit's docblock: an item with zero rows
     * here is unaffected, so this is purely additive.
     */
    public function storeUnit(Request $request, Item $item): RedirectResponse
    {
        $item->units()->create($this->validatedUnit($request, $item));

        return redirect()->route('tenant.items.index')->with('status', 'Unit added.');
    }

    public function updateUnit(Request $request, Item $item, ItemUnit $itemUnit): RedirectResponse
    {
        abort_unless($itemUnit->item_id === $item->id, 404);

        $itemUnit->update($this->validatedUnit($request, $item, $itemUnit));

        return redirect()->route('tenant.items.index')->with('status', 'Unit updated.');
    }

    public function destroyUnit(Item $item, ItemUnit $itemUnit): RedirectResponse
    {
        abort_unless($itemUnit->item_id === $item->id, 404);

        try {
            $blocker = DB::transaction(function () use ($itemUnit): ?string {
                $locked = ItemUnit::query()->whereKey($itemUnit->getKey())->lockForUpdate()->firstOrFail();

                if ($blocker = $locked->deletionBlocker()) {
                    return $blocker;
                }

                $locked->delete();

                return null;
            });
        } catch (LogicException $exception) {
            return back()->withErrors(['item_unit' => $exception->getMessage()]);
        } catch (QueryException) {
            return back()->withErrors([
                'item_unit' => "Unit \"{$itemUnit->name}\" is used by another record, so it cannot be deleted. Mark it inactive instead.",
            ]);
        }

        if ($blocker !== null) {
            return back()->withErrors(['item_unit' => "Unit \"{$itemUnit->name}\": {$blocker}"]);
        }

        return redirect()->route('tenant.items.index')->with('status', 'Unit deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedUnit(Request $request, Item $item, ?ItemUnit $itemUnit = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('item_units', 'name')->where('item_id', $item->id)->ignore($itemUnit?->id),
            ],
            // At least 1, at most 4 decimals. The item's own `unit` is by
            // definition the SMALLEST unit it is counted in, so an alternate
            // unit always contains a whole number (or a fraction >= 1) of
            // them: a "Box" is 12 pcs, never 1/12 of one. Audit P1 found
            // factors below 1 accepted at 4 decimals, so "1/12" was stored
            // as 0.0833 and 12 pieces drifted to 0.9996 base units - a
            // permanent, compounding loss of stock. More than 4 decimals is
            // rejected rather than silently rounded (the same rule as every
            // other quantity column, CONTRACTS C2).
            'conversion_factor' => ['required', 'numeric', 'min:1', 'decimal:0,4'],
            'purchase_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'sale_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'mrp' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            // Per-unit barcode (item 6): a "Box of 12" scans differently
            // than a single piece.
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('item_units', 'barcode')->ignore($itemUnit?->id)],
            'is_active' => ['boolean'],
        ], [
            'conversion_factor.min' => 'The conversion must be at least 1: the item\'s own unit is its smallest unit, so an alternate unit holds one or more of them.',
        ]);
    }

    /**
     * Downloads a blank CSV template with the exact header this app's import
     * expects, plus one example row.
     */
    public function importSampleExcel()
    {
        return Excel::download(new ItemSampleExport, 'item-import-sample.xlsx');
    }

    public function importTemplate(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, self::IMPORT_COLUMNS);
            fputcsv($handle, ['Bottled Water 1L', 'Beverages', '', 'pcs', '2201.10.00', '', '10', '15.00', '20.00', 'yes', 'yes', 'EXE8', 'trading']);
            fclose($handle);
        }, 'item-import-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * All-or-nothing validated bulk import: every row is validated first and
     * if ANY row is invalid, no item is created and every row error is
     * returned so the file can be fixed and re-uploaded. category/subcategory
     * are resolved by name (case-insensitive) since a spreadsheet operator
     * can't reasonably be expected to know internal ids - an unknown name is
     * itself a row error, same as any other invalid row, as is a name that
     * already exists (items.name is unique) or repeats in the file. When all
     * rows pass they are created one at a time (not a raw bulk insert) inside
     * a single transaction so a failure partway through can't leave a
     * half-imported file.
     */
    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
        ]);

        $rows = $this->parseCsvRows($request->file('file'));

        if ($rows === null || ! array_key_exists('name', $rows[0])) {
            return back()->withErrors(['file' => 'That file could not be read. Make sure it matches the downloaded template and has a "name" column.']);
        }

        $categories = ItemCategory::all(['id', 'name'])->keyBy(fn (ItemCategory $category) => strtolower($category->name));
        $subcategories = ItemSubcategory::all(['id', 'item_category_id', 'name']);

        // Matched by code first ("EXE8"), then by name, and only against the
        // expense/fixed-asset accounts an item is allowed to post to - a
        // spreadsheet operator can't be expected to know internal ids.
        $postingAccounts = $this->postingAccountOptions();

        $existingNames = Item::query()->pluck('name')
            ->mapWithKeys(fn (string $existing) => [strtolower(trim($existing)) => true])
            ->all();
        $seenNames = [];
        $seenBarcodes = [];
        $skipped = [];
        $validRows = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // +1 for the 0-based index, +1 for the header row.
            $name = $row['name'] ?? '';
            $categoryName = trim($row['category'] ?? '');
            $subcategoryName = trim($row['subcategory'] ?? '');
            $barcode = $row['barcode'] ?? '';

            $category = $categoryName !== '' ? $categories->get(strtolower($categoryName)) : null;

            if ($categoryName === '') {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => 'A category is required.'];

                continue;
            }

            if (! $category) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => "Unknown item category \"{$categoryName}\"."];

                continue;
            }

            $subcategoryId = null;

            if ($subcategoryName !== '') {
                $subcategory = $subcategories->first(
                    fn (ItemSubcategory $candidate) => $candidate->item_category_id === $category->id
                        && strtolower($candidate->name) === strtolower($subcategoryName),
                );

                if (! $subcategory) {
                    $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => "Unknown subcategory \"{$subcategoryName}\" under category \"{$categoryName}\"."];

                    continue;
                }

                $subcategoryId = $subcategory->id;
            }

            $inventoryClass = $this->parseInventoryClass($row['inventory_class'] ?? '');

            if ($inventoryClass === null) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => 'Unknown inventory class "'.trim($row['inventory_class'] ?? '').'" - use trading, raw_material, finished_good or service.'];

                continue;
            }

            // A service is never stocked, whatever the is_stockable column says.
            $isStockable = $inventoryClass !== InventoryClass::Service
                && $this->parseBoolean($row['is_stockable'] ?? '', true);

            if ($inventoryClass->isPerpetual() && ! $isStockable) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => "A {$inventoryClass->label()} item must be stockable."];

                continue;
            }

            $postingAccountName = trim($row['posting_account'] ?? '');
            $postingAccountId = null;

            if ($postingAccountName !== '') {
                $match = $postingAccounts->first(
                    fn (array $account) => strtolower((string) $account['code']) === strtolower($postingAccountName)
                        || strtolower($account['name']) === strtolower($postingAccountName),
                );

                if (! $match) {
                    $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => "Unknown posting account \"{$postingAccountName}\" - it must be an expense or fixed asset account."];

                    continue;
                }

                $postingAccountId = $match['id'];
            }

            $data = [
                'name' => $name,
                'unit' => $row['unit'] ?? '',
                'hs_code' => $row['hs_code'] ?? '',
                'barcode' => $barcode,
                'min_stock' => $row['min_stock'] ?? '',
                'purchase_rate' => $row['purchase_rate'] ?? '',
                'sale_rate' => $row['sale_rate'] ?? '',
            ];

            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'unit' => ['required', 'string', 'max:50'],
                'hs_code' => ['nullable', 'string', 'max:30'],
                'barcode' => ['nullable', 'string', 'max:100', Rule::unique('items', 'barcode')],
                'min_stock' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
                'purchase_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
                'sale_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            ]);

            if ($validator->fails()) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => $validator->errors()->first()];

                continue;
            }

            $nameKey = strtolower(trim($name));

            if (isset($existingNames[$nameKey])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => 'An item with this name already exists.'];

                continue;
            }

            if (isset($seenNames[$nameKey])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => 'Duplicate item name already used earlier in this file.'];

                continue;
            }

            $barcodeKey = strtolower(trim($barcode));

            if ($barcodeKey !== '' && isset($seenBarcodes[$barcodeKey])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $name, 'reason' => 'Duplicate barcode already used earlier in this file.'];

                continue;
            }

            if ($barcodeKey !== '') {
                $seenBarcodes[$barcodeKey] = true;
            }

            $seenNames[$nameKey] = true;

            $validRows[] = [
                'item_category_id' => $category->id,
                'item_subcategory_id' => $subcategoryId,
                'account_id' => $postingAccountId,
                'name' => $data['name'],
                'unit' => $data['unit'],
                'hs_code' => $data['hs_code'] === '' ? null : $data['hs_code'],
                'barcode' => $barcode === '' ? null : $barcode,
                'min_stock' => $data['min_stock'] === '' ? null : $data['min_stock'],
                'purchase_rate' => $data['purchase_rate'] === '' ? null : $data['purchase_rate'],
                'sale_rate' => $data['sale_rate'] === '' ? null : $data['sale_rate'],
                'is_vatable' => $this->parseBoolean($row['is_vatable'] ?? '', false),
                'is_stockable' => $isStockable,
                'inventory_class' => $inventoryClass,
            ];
        }

        if ($skipped !== []) {
            return redirect()->route('tenant.items.index')
                ->with('importResult', ['imported' => 0, 'skipped' => $skipped]);
        }

        $imported = 0;

        DB::transaction(function () use ($validRows, &$imported): void {
            foreach ($validRows as $data) {
                Item::create($data);
                $imported++;
            }
        });

        return redirect()->route('tenant.items.index')
            ->with('status', "Imported {$imported} item(s).")
            ->with('importResult', ['imported' => $imported, 'skipped' => []]);
    }

    /**
     * Blank -> $default, otherwise a lenient truthy check (matches how a
     * spreadsheet user is likely to type it: "yes"/"y"/"true"/"1").
     */
    private function parseBoolean(string $value, bool $default): bool
    {
        $value = strtolower(trim($value));

        if ($value === '') {
            return $default;
        }

        return in_array($value, ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * Blank -> Trading. Accepts the stored value ("raw_material") or the
     * label ("Raw Material"), case-insensitively, with spaces, hyphens and
     * underscores treated alike. Null for anything else.
     */
    private function parseInventoryClass(string $value): ?InventoryClass
    {
        $normalised = str_replace([' ', '-'], '_', strtolower(trim($value)));

        if ($normalised === '') {
            return InventoryClass::Trading;
        }

        return InventoryClass::tryFrom($normalised);
    }

    /**
     * Validated item attributes. `inventory_class` is optional on the wire:
     * left out on create it is Trading, left out on update the item keeps
     * its class, so older clients and the existing tests post unchanged.
     *
     * Two MC1 rules ride on top of the field rules: a raw material or
     * finished good item must be stockable (perpetual value with no stock
     * behind it cannot exist), and the class cannot change once the item
     * has any stock movement (checked again under lock in update()). A
     * service item is always saved non-stockable, whatever was posted; the
     * class-change rule keeps an item with stock from becoming one.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Item $item = null): array
    {
        $data = $this->validatedFields($request, $item);

        if (($data['inventory_class'] ?? null) === null) {
            unset($data['inventory_class']);

            if ($item === null) {
                $data['inventory_class'] = InventoryClass::Trading->value;
            }
        }

        $class = InventoryClass::from($data['inventory_class'] ?? $item?->inventory_class?->value ?? InventoryClass::Trading->value);

        if ($class === InventoryClass::Service) {
            $data['is_stockable'] = false;
        }

        $isStockable = array_key_exists('is_stockable', $data) ? (bool) $data['is_stockable'] : ($item?->is_stockable ?? true);

        if ($class->isPerpetual() && ! $isStockable) {
            throw ValidationException::withMessages([
                'is_stockable' => "A {$class->label()} item must be stockable: its value is carried in the books through its stock movements.",
            ]);
        }

        if ($item !== null) {
            $this->assertClassChangeAllowed($item, $data['inventory_class'] ?? null);
        }

        return $data;
    }

    /**
     * Refuses to change the class of an item that has any stock movement,
     * cancelled ones included (MC1). Its value already sits in one account
     * (AS11 at year-end, or AS12 / AS14), and a new class would leave that
     * value stranded in the wrong one. A no-op when the class is unchanged.
     */
    private function assertClassChangeAllowed(Item $item, ?string $newClass): void
    {
        if ($newClass === null || $newClass === ($item->inventory_class ?? InventoryClass::Trading)->value) {
            return;
        }

        if ($item->stockMovements()->exists()) {
            throw ValidationException::withMessages([
                'inventory_class' => "The inventory class of \"{$item->name}\" cannot be changed: it already has stock movements, and its stock value is already in the books under its current class.",
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFields(Request $request, ?Item $item = null): array
    {
        return $request->validate([
            'item_category_id' => ['required', 'exists:item_categories,id'],
            'item_subcategory_id' => [
                'nullable', 'exists:item_subcategories,id',
                function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                    if ($value && ItemSubcategory::find($value)?->item_category_id !== (int) $request->item_category_id) {
                        $fail('The selected subcategory does not belong to the selected category.');
                    }
                },
            ],
            'brand_id' => ['nullable', 'exists:brands,id'],
            // The ledger account this item's purchases are debited to
            // (Purchase::post() falls back to EXE8 "Purchases Account" when
            // it is null). Audit P1: there was no way to set it in the UI at
            // all, so a service item and a capital item both landed in
            // EXE8. Restricted to Expense and Fixed Asset accounts, because
            // those are the only two things buying an item can be.
            'account_id' => ['nullable', $this->postingAccountRule()],
            // Case-insensitive (audit section 4 polish, "item name
            // uniqueness"): "Coke 500ml" and "coke 500ml" are the same
            // product to a clerk typing a bill, and a plain unique rule on
            // MySQL's default collation would already reject one of them but
            // silently allow it on SQLite - this closure makes the rule
            // portable and explicit.
            'name' => ['required', 'string', 'max:255', $this->uniqueNameRule($item)],
            'description' => ['nullable', 'string'],
            'unit' => ['required', 'string', 'max:50'],
            'hs_code' => ['nullable', 'string', 'max:30'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('items', 'barcode')->ignore($item?->id)],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'expiry_date' => ['nullable', 'date'],
            'purchase_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'sale_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            // Base-unit MRP (item 6), alongside the per-alternate-unit
            // item_units.mrp that already existed.
            'mrp' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'image' => ['nullable', 'image', 'max:2048'],
            'is_vatable' => ['boolean'],
            'is_stockable' => ['boolean'],
            'is_active' => ['boolean', $this->stillStockedRule($request, $item)],
            'inventory_class' => ['nullable', Rule::enum(InventoryClass::class)],
        ]);
    }

    /**
     * Refuses to deactivate an item that still has stock on hand (audit P3).
     * An inactive item disappears from every picker, so the quantity would
     * sit in the valuation and the Balance Sheet with no way to sell, adjust
     * or transfer it out. The item has to be emptied first.
     */
    private function stillStockedRule(Request $request, ?Item $item): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request, $item): void {
            // Nothing to guard when creating, when the item is staying (or
            // becoming) active, or when it was already inactive.
            if ($item === null || filter_var($value, FILTER_VALIDATE_BOOLEAN) || ! $item->is_active) {
                return;
            }

            $onHand = $item->currentStock();

            if (! $onHand->isZero()) {
                $fail($this->stillStockedMessage($request, $item, $onHand));
            }
        };
    }

    /**
     * The deactivate guard's refusal. The guard needs the company-wide
     * quantity (stock in any store keeps the item active), but quoting that
     * number to a branch-restricted user of a multi-branch company would tell
     * them what the other branches hold (BR22 C1), so they get the same
     * refusal without the figure. Everyone else gets today's exact text.
     */
    private function stillStockedMessage(Request $request, Item $item, Quantity $onHand): string
    {
        if (ActiveBranchSelection::isMultiBranch($request) && BranchContext::allowedBranchIds() !== null) {
            return "\"{$item->name}\" still has stock. Clear the stock first, or leave the item active.";
        }

        return "\"{$item->name}\" still has {$onHand->formatQuantity()} {$item->unit} in stock. Clear the stock first, or leave the item active.";
    }

    /**
     * Bulk "mark vatable" (item 6): flips every named item to vatable in one
     * request, for a tenant that just discovered a whole category should
     * have been charging VAT all along instead of editing each one by hand.
     */
    public function markVatable(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'distinct', 'exists:items,id'],
        ]);

        $updated = Item::whereIn('id', $data['item_ids'])->update(['is_vatable' => true]);

        return redirect()->route('tenant.items.index')->with('status', "Marked {$updated} item(s) vatable.");
    }

    public function markNonVatable(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'distinct', 'exists:items,id'],
        ]);

        $updated = Item::whereIn('id', $data['item_ids'])->update(['is_vatable' => false]);

        return redirect()->route('tenant.items.index')->with('status', "Marked {$updated} item(s) non-vatable.");
    }

    public function markInactive(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'distinct', 'exists:items,id'],
        ]);

        $items = Item::whereIn('id', $data['item_ids'])->get();
        $deactivated = 0;
        $skipped = 0;

        foreach ($items as $item) {
            if ($item->is_active) {
                $onHand = $item->currentStock();
                if (! $onHand->isZero()) {
                    $skipped++;

                    continue;
                }
                $item->update(['is_active' => false]);
                $deactivated++;
            }
        }

        if ($skipped > 0) {
            return redirect()->route('tenant.items.index')
                ->with('status', "Marked {$deactivated} item(s) inactive. {$skipped} item(s) skipped because they still have stock on hand.");
        }

        return redirect()->route('tenant.items.index')
            ->with('status', "Marked {$deactivated} item(s) inactive.");
    }

    /**
     * Per-unit barcode scan (item 6): a scanner fires this on Sales/Create,
     * Pos.vue and Purchases/Create (cross-file wiring, those pages are owned
     * elsewhere - see this task's final report) with whatever code it read.
     * `item_units.barcode` is checked first, since it is the more specific
     * match (a "Box of 12" and its own single piece can scan two different
     * codes for the same item); `items.barcode` - the base unit's own code -
     * is the fallback. `item_unit_id` in the response is null for a
     * base-unit match, exactly like every document line that has not picked
     * an alternate unit.
     */
    public function lookupBarcode(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code', ''));

        if ($code === '') {
            return response()->json(['message' => 'A barcode is required.'], 422);
        }

        $unit = ItemUnit::query()->where('barcode', $code)->with('item.units')->first();

        if ($unit) {
            return response()->json([
                'item' => $unit->item,
                'item_unit_id' => $unit->id,
            ]);
        }

        $item = Item::query()->where('barcode', $code)->with('units')->first();

        if ($item) {
            return response()->json([
                'item' => $item,
                'item_unit_id' => null,
            ]);
        }

        return response()->json(['message' => 'No item or unit matches this barcode.'], 404);
    }

    /**
     * A plain `Rule::unique` is case-sensitive on SQLite's default BINARY
     * collation (though not on MySQL's default utf8mb4_unicode_ci), so this
     * closure checks LOWER(name) directly instead, portable across both.
     */
    private function uniqueNameRule(?Item $item): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($item): void {
            $exists = Item::query()
                ->whereRaw('LOWER(name) = ?', [strtolower((string) $value)])
                ->when($item !== null, fn ($query) => $query->whereKeyNot($item->id))
                ->exists();

            if ($exists) {
                $fail('An item with this name already exists.');
            }
        };
    }

    /**
     * `account_id` must be one of the accounts postingAccountOptions() offers,
     * not any account at all: a plain `exists:accounts,id` would happily let
     * an item post its purchases into Sundry Debtors.
     */
    private function postingAccountRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! $this->postingAccountOptions()->contains(fn (array $account) => $account['id'] === (int) $value)) {
                $fail('The posting account must be an expense or fixed asset account.');
            }
        };
    }

    /**
     * Accounts an item may post to: anything under the Expenses head (a
     * normal stock or service purchase) plus the Fixed Assets group (a
     * capital item). Resolved in PHP rather than SQL because an account hangs
     * off either a group or a subgroup, never both (see Account::booted()),
     * so the head is two different joins away and the table is small enough
     * that one eager-loaded read is cheaper than the union. Never the
     * inter-branch control accounts (Stock Received from Branches sits under
     * Purchase Accounts): only the system posts them (BranchAccounts). The
     * picker, postingAccountRule() and the import all read this list.
     *
     * @return SupportCollection<int, array{id: int, code: ?string, name: string, label: string}>
     */
    private function postingAccountOptions(): SupportCollection
    {
        return $this->postingAccounts ??= BranchAccounts::exclude(Account::query())
            ->with(['group.accountHead', 'subgroup.accountGroup.accountHead'])
            ->orderBy('name')
            ->get()
            ->filter(function (Account $account): bool {
                $group = $account->group ?? $account->subgroup?->accountGroup;

                return $group?->name === 'Fixed Assets'
                    || ($group?->accountHead->name ?? null) === 'Expenses';
            })
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'label' => $account->code ? "{$account->code} - {$account->name}" : $account->name,
            ])
            ->values();
    }

    private function storeImage(UploadedFile $image): string
    {
        return $image->store('items/'.tenant('id'), self::IMAGE_DISK);
    }

    private function deleteImage(?string $path): void
    {
        if ($path) {
            Storage::disk(self::IMAGE_DISK)->delete($path);
        }
    }
}
