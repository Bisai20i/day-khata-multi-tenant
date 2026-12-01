<script setup>
import { computed, h, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Badge from '@/components/ui/Badge.vue';
import DataTable from '@/components/ui/DataTable.vue';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import { Barcode, BookOpen, Download, Ellipsis, Info, Pencil, Plus, Power, RotateCcw, Ruler, Upload } from '@lucide/vue';
import ItemsIndexFormModal from '@/components/inventory/ItemsIndexFormModal.vue';
import ItemsIndexImportModal from '@/components/inventory/ItemsIndexImportModal.vue';
import ItemsIndexUnitsModal from '@/components/inventory/ItemsIndexUnitsModal.vue';
import ItemsIndexBarcodeModal from '@/components/inventory/ItemsIndexBarcodeModal.vue';
import { useToast } from '@/composables/useToast';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';
import { useStockScopeLabel } from '@/composables/useStockScopeLabel';
import { formatQuantity, formatRate } from '@/lib/money.js';
import { todayInKathmandu } from '@/lib/format.js';
import { itemLedgerUrl } from '@/lib/itemLedger.js';

defineOptions({ layout: AppLayout });

const props = defineProps({
    categories: {
        type: Array,
        default: () => [],
    },
    subcategories: {
        type: Array,
        default: () => [],
    },
    brands: {
        type: Array,
        default: () => [],
    },
    items: {
        type: Array,
        default: () => [],
    },
    // Exact decimal strings keyed by item id, never numbers - see
    // ItemController::index().
    stockByItem: {
        type: Object,
        default: () => ({}),
    },
    // Expense and Fixed Asset accounts an item may post its purchases to.
    postingAccounts: {
        type: Array,
        default: () => [],
    },
    // [{ value, label }] for Trading / Raw Material / Finished Good (MC1).
    // Each item also carries `has_stock_movements`, which locks its class.
    inventoryClasses: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const { toast } = useToast();
const { confirm } = useConfirm();
useLayoutChrome('Items');

// Create/edit/toggle-active all redirect back to this same route/component - Inertia
// patches the already-mounted instance rather than remounting it, so a plain
// onMounted only ever catches the very first page load, not any subsequent
// in-place action. Watching the flash prop directly (with immediate: true to
// preserve the original on-load behavior) catches every update instead.
watch(
    () => page.props.flash?.status,
    (status) => {
        if (status) toast({ message: status, variant: 'success' });
    },
    { immediate: true },
);

const activeTab = ref('active'); // 'active' | 'inactive'

const search = ref('');

// Client-side search (the list is loaded unpaginated): case-insensitive,
// trimmed match across the text fields a user is likely to type.
const searchedItems = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (term === '') return props.items;
    return props.items.filter((item) =>
        [
            item.name,
            item.barcode,
            item.hs_code,
            item.description,
            item.category?.name,
            item.subcategory?.name,
            item.brand?.name,
        ].some((value) => value != null && String(value).toLowerCase().includes(term)),
    );
});

const activeItems = computed(() => searchedItems.value.filter((item) => item.is_active));
const inactiveItems = computed(() => searchedItems.value.filter((item) => !item.is_active));
const displayedItems = computed(() => (activeTab.value === 'active' ? activeItems.value : inactiveItems.value));

// The Excel export follows the current tab and search.
const exportUrl = computed(() => {
    const term = search.value.trim();
    return `/items/export?tab=${activeTab.value}${term !== '' ? `&search=${encodeURIComponent(term)}` : ''}`;
});

const formModal = ref(null);
const importModal = ref(null);
const unitsModal = ref(null);
const barcodeModal = ref(null);

function openCreate() {
    formModal.value.openCreate();
}

function openEdit(item) {
    formModal.value.openEdit(item);
}

function openImport() {
    importModal.value.openImport();
}

function openUnits(item) {
    unitsModal.value.openUnits(item);
}

function openBarcodeModal(item) {
    barcodeModal.value.openBarcodeModal(item);
}

// "0.0000" when the item has never moved. Kept as a string all the way to
// the formatter: this is a quantity, so it never goes through Number().
function stockOnHand(item) {
    return props.stockByItem[item.id] ?? '0.0000';
}

// What stockByItem covers in a multi-branch company (server-sent
// `stockScope`); no suffix otherwise, so the labels are unchanged.
const { withStockScope } = useStockScopeLabel();

async function markInactive(item) {
    const onHand = Number(stockOnHand(item));
    if (onHand !== 0) {
        toast({
            message: `"${item.name}" still has ${formatQuantity(stockOnHand(item))} ${item.unit} ${withStockScope('in stock')}. Clear the stock first, or leave the item active.`,
            variant: 'danger',
        });
        return;
    }

    const confirmed = await confirm({
        title: 'Mark Item Inactive?',
        message: `Mark "${item.name}" as inactive? Inactive items are hidden from sales, purchase, and stock entry forms. Historical reports and ledger data remain preserved.`,
        tone: 'danger',
        confirmLabel: 'Mark Inactive',
    });

    if (!confirmed) return;

    router.patch(
        `/items/${item.id}/toggle-active`,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                if (errors.item) {
                    toast({ message: errors.item, variant: 'danger' });
                }
            },
        },
    );
}

async function reactivate(item) {
    const confirmed = await confirm({
        title: 'Reactivate Item?',
        message: `Reactivate "${item.name}"? This item will be restored to sales, purchase, and stock entry forms.`,
        tone: 'purple',
        confirmLabel: 'Reactivate',
    });

    if (!confirmed) return;

    router.patch(
        `/items/${item.id}/toggle-active`,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                if (errors.item) {
                    toast({ message: errors.item, variant: 'danger' });
                }
            },
        },
    );
}

// Client-side only - mirrors Item::scopeExpired()/scopeExpiringSoon()'s
// boundary rule (an item expiring exactly today counts as expired, not
// expiring soon) using plain "YYYY-MM-DD" string comparison, which sorts
// correctly the same way whereDate() does server-side. item.expiry_date may
// be null (most items won't have one) or a full ISO datetime string, hence
// the slice(0, 10).
//
// "Today" is today in Kathmandu, not in UTC: toISOString() returns the UTC
// day, so between midnight and 05:44 local time it named yesterday and an
// item expiring today was shown as still good (contract C8).
const EXPIRING_SOON_WITHIN_DAYS = 30;

function expiryStatus(item) {
    if (!item.expiry_date) return null;

    const expiry = item.expiry_date.slice(0, 10);
    const today = todayInKathmandu();
    if (expiry <= today) return 'expired';

    const soonUntil = new Date();
    soonUntil.setDate(soonUntil.getDate() + EXPIRING_SOON_WITHIN_DAYS);
    if (expiry <= todayInKathmandu(soonUntil)) return 'soon';

    return null;
}

// Bulk "mark vatable" (item 6): a plain array of selected item ids, not a
// Set - Vue's reactivity tracks array mutation fine here and it serializes
// straight into the request body with no extra conversion.
const selectedItemIds = ref([]);

// Also cleared on search so a selection can never include rows now hidden.
watch([activeTab, search], () => {
    selectedItemIds.value = [];
});

function isSelected(item) {
    return selectedItemIds.value.includes(item.id);
}

function toggleSelected(item) {
    selectedItemIds.value = isSelected(item)
        ? selectedItemIds.value.filter((id) => id !== item.id)
        : [...selectedItemIds.value, item.id];
}

function toggleSelectAll() {
    const currentList = displayedItems.value;
    const allSelected = currentList.length > 0 && currentList.every((item) => selectedItemIds.value.includes(item.id));
    if (allSelected) {
        const currentIds = new Set(currentList.map((i) => i.id));
        selectedItemIds.value = selectedItemIds.value.filter((id) => !currentIds.has(id));
    } else {
        const set = new Set([...selectedItemIds.value, ...currentList.map((i) => i.id)]);
        selectedItemIds.value = Array.from(set);
    }
}

const bulkActionForm = useForm({ item_ids: [] });

function runBulkAction(url) {
    if (selectedItemIds.value.length === 0) return;

    bulkActionForm.item_ids = [...selectedItemIds.value];
    bulkActionForm.post(url, {
        preserveScroll: true,
        onSuccess: () => {
            selectedItemIds.value = [];
        },
    });
}

function markSelectedVatable() {
    runBulkAction('/items/mark-vatable');
}

function markSelectedNonVatable() {
    runBulkAction('/items/mark-non-vatable');
}

function markSelectedInactive() {
    runBulkAction('/items/mark-inactive');
}

const { can } = usePermissions();

// Only offered with items.edit: the bulk action posts to /items/mark-vatable.
const selectColumn = {
    id: 'select',
    header: () => {
        const currentList = displayedItems.value;
        const isAllChecked = currentList.length > 0 && currentList.every((item) => selectedItemIds.value.includes(item.id));
        return h('input', {
            type: 'checkbox',
            class: 'size-4 border-[1.5px] border-border',
            checked: isAllChecked,
            onChange: toggleSelectAll,
        });
    },
    numeric: false,
    cell: ({ row }) =>
        h('input', {
            type: 'checkbox',
            class: 'size-4 border-[1.5px] border-border',
            checked: isSelected(row.original),
            onChange: () => toggleSelected(row.original),
        }),
};

const columns = [
    ...(can('items.edit') ? [selectColumn] : []),
    {
        id: 'image',
        header: '',
        numeric: false,
        cell: ({ row }) =>
            row.original.image_path
                ? h('img', {
                      src: `/storage/${row.original.image_path}`,
                      alt: row.original.name,
                      class: 'h-8 w-8 border-[1.5px] border-border object-cover',
                  })
                : h('div', { class: 'h-8 w-8 border-[1.5px] border-dashed border-border' }),
    },
    { accessorKey: 'name', header: 'Name' },
    {
        id: 'category',
        header: 'Category',
        numeric: false,
        cell: ({ row }) => row.original.category.name,
    },
    {
        id: 'subcategory',
        header: 'Subcategory',
        numeric: false,
        cell: ({ row }) => row.original.subcategory?.name ?? '-',
    },
    { accessorKey: 'unit', header: 'Unit', numeric: false },
    {
        id: 'brand',
        header: 'Brand',
        numeric: false,
        cell: ({ row }) => row.original.brand?.name ?? '-',
    },
    {
        id: 'stock',
        header: () => withStockScope('In stock'),
        numeric: true,
        // 4-decimal quantities shown as quantities, trailing zeros trimmed -
        // audit P3 found this column rendering a 4dp value at 2dp.
        cell: ({ row }) => {
            if (!row.original.is_stockable) return '-';
            const onHand = Number(stockOnHand(row.original));
            const minimum = Number(row.original.min_stock ?? 0);
            const isOutOfStock = onHand <= 0;
            const badge =
                !isOutOfStock && minimum > 0 && onHand <= minimum
                    ? h(Badge, { variant: 'warning', pill: true }, () => 'Low stock')
                    : null;
            return h('div', { class: 'flex flex-col items-end gap-1' }, [
                h(
                    'span',
                    { class: isOutOfStock ? 'font-bold text-danger' : undefined },
                    formatQuantity(stockOnHand(row.original)),
                ),
                badge,
            ]);
        },
    },
    {
        id: 'purchase_rate',
        header: 'Purchase rate',
        numeric: true,
        // formatRate, not toFixed(2): a rate legitimately carries 4 decimals
        // and 12.3456 must not print as 12.35 (audit P0-1/P3).
        cell: ({ row }) => (row.original.purchase_rate != null ? formatRate(row.original.purchase_rate) : '-'),
    },
    {
        id: 'sale_rate',
        header: 'Sale rate',
        numeric: true,
        cell: ({ row }) => (row.original.sale_rate != null ? formatRate(row.original.sale_rate) : '-'),
    },
    {
        id: 'expiry',
        header: 'Expiry',
        numeric: false,
        cell: ({ row }) => {
            const status = expiryStatus(row.original);
            if (status === 'expired') return h(Badge, { variant: 'danger', pill: true }, () => 'Expired');
            if (status === 'soon') return h(Badge, { variant: 'warning', pill: true }, () => 'Expiring soon');
            return '-';
        },
    },
    {
        id: 'vatable',
        header: 'Vatable',
        numeric: false,
        cell: ({ row }) =>
            h(Badge, { variant: row.original.is_vatable ? 'success' : 'neutral', pill: true }, () =>
                row.original.is_vatable ? 'Vatable' : 'Not vatable',
            ),
    },
    {
        id: 'active',
        header: 'Active',
        numeric: false,
        cell: ({ row }) =>
            h(Badge, { variant: row.original.is_active ? 'success' : 'neutral', pill: true }, () =>
                row.original.is_active ? 'Active' : 'Inactive',
            ),
    },
    {
        id: 'actions',
        header: '',
        numeric: false,
        cell: ({ row }) => {
            const item = row.original;
            const moreActions = moreActionsFor(item);

            if (!can('items.edit') && moreActions.length === 0) {
                return null;
            }

            const buttons = [];

            if (can('items.edit')) {
                buttons.push(
                    h(
                        Tooltip,
                        { label: 'Edit' },
                        () =>
                            h(
                                'button',
                                {
                                    type: 'button',
                                    class: 'flex h-[26px] w-[26px] items-center justify-center bg-primary-tint text-primary transition-[filter] duration-150 ease-out hover:brightness-95',
                                    'aria-label': 'Edit',
                                    onClick: () => openEdit(item),
                                },
                                [h(Pencil, { class: 'h-[13px] w-[13px]', 'aria-hidden': 'true' })],
                            ),
                    ),
                );

                if (item.is_active) {
                    buttons.push(
                        h(
                            Tooltip,
                            { label: 'Mark Inactive' },
                            () =>
                                h(
                                    'button',
                                    {
                                        type: 'button',
                                        class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 ease-out hover:bg-danger-bg hover:text-danger',
                                        'aria-label': 'Mark Inactive',
                                        onClick: () => markInactive(item),
                                    },
                                    [h(Power, { class: 'h-[13px] w-[13px]', 'aria-hidden': 'true' })],
                                ),
                        ),
                    );
                } else {
                    buttons.push(
                        h(
                            Tooltip,
                            { label: 'Reactivate' },
                            () =>
                                h(
                                    'button',
                                    {
                                        type: 'button',
                                        class: 'inline-flex h-[26px] items-center gap-1 border-[1.5px] border-[#BBF7D0] bg-[#F0FDF4] px-2 text-xs font-semibold text-success transition-colors hover:bg-success-bg',
                                        'aria-label': 'Reactivate',
                                        onClick: () => reactivate(item),
                                    },
                                    [h(RotateCcw, { class: 'size-3.5', 'aria-hidden': 'true' }), 'Reactivate'],
                                ),
                        ),
                    );
                }
            }

            if (moreActions.length > 0) {
                buttons.push(
                    h(
                        DropdownMenu,
                        { align: 'end' },
                        {
                            trigger: () =>
                                h(
                                    'button',
                                    {
                                        type: 'button',
                                        class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 ease-out hover:bg-primary-tint hover:text-primary data-[state=open]:bg-primary-tint data-[state=open]:text-primary',
                                        'aria-label': 'More actions',
                                        title: 'More actions',
                                    },
                                    [h(Ellipsis, { class: 'h-[13px] w-[13px]', 'aria-hidden': 'true' })],
                                ),
                            default: () =>
                                moreActions.map((action) =>
                                    h(DropdownMenuItem, { key: action.label, onSelect: action.run }, () => [
                                        h(action.icon, { class: 'size-3.5', 'aria-hidden': 'true' }),
                                        action.label,
                                    ]),
                                ),
                        },
                    ),
                );
            }

            return h('div', { class: 'flex items-center justify-end gap-2' }, buttons);
        },
    },
];

/** The secondary row actions shown under the "More" button, filtered by permission. */
function moreActionsFor(item) {
    return [
        can('stock_reports.view') && {
            label: 'Ledger',
            icon: BookOpen,
            run: () => router.visit(itemLedgerUrl(item.id)),
        },
        can('items.edit') && { label: 'Units', icon: Ruler, run: () => openUnits(item) },
        can('items.print') && { label: 'Print barcode', icon: Barcode, run: () => openBarcodeModal(item) },
    ].filter(Boolean);
}
</script>

<template>
    <div>
        <PageHeader title="Items" description="Items: the products you buy and sell, with their unit, rates and stock level.">
            <Button v-if="can('items.create')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New item
            </Button>
            <Button v-if="can('items.export')" as="a" :href="exportUrl" variant="secondary" tone="neutral">
                <Download class="size-4" />
                Export
            </Button>
        </PageHeader>

        <Card variant="panel" class="bg-white">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b-[1.5px] border-border pb-2">
                <div class="flex items-center gap-1">
                    <button
                        type="button"
                        :class="[
                            'px-3 py-1.5 text-xs font-bold border-b-2 transition-colors',
                            activeTab === 'active'
                                ? 'border-primary text-primary'
                                : 'border-transparent text-text-muted hover:text-text-base',
                        ]"
                        @click="activeTab = 'active'"
                    >
                        Active Items ({{ activeItems.length }})
                    </button>
                    <button
                        type="button"
                        :class="[
                            'px-3 py-1.5 text-xs font-bold border-b-2 transition-colors',
                            activeTab === 'inactive'
                                ? 'border-primary text-primary'
                                : 'border-transparent text-text-muted hover:text-text-base',
                        ]"
                        @click="activeTab = 'inactive'"
                    >
                        Inactive Items ({{ inactiveItems.length }})
                    </button>
                </div>

                <div class="w-full sm:w-72">
                    <Input v-model="search" type="search" placeholder="Search items by name, barcode, category..." />
                </div>

                <div v-if="can('items.import') || can('opening_stock.import') || selectedItemIds.length > 0" class="ml-auto flex flex-wrap items-center gap-2">
                    <div v-if="selectedItemIds.length > 0" class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs font-semibold text-text-muted">{{ selectedItemIds.length }} selected:</span>
                        <Button
                            variant="secondary"
                            tone="neutral"
                            type="button"
                            :disabled="bulkActionForm.processing"
                            @click="markSelectedVatable"
                        >
                            Mark vatable
                        </Button>
                        <Button
                            variant="secondary"
                            tone="neutral"
                            type="button"
                            :disabled="bulkActionForm.processing"
                            @click="markSelectedNonVatable"
                        >
                            Mark non-vatable
                        </Button>
                        <Button
                            v-if="activeTab !== 'inactive'"
                            variant="secondary"
                            tone="danger"
                            type="button"
                            :disabled="bulkActionForm.processing"
                            @click="markSelectedInactive"
                        >
                            Mark inactive
                        </Button>
                    </div>
                    <Button
                        v-if="can('opening_stock.import')"
                        variant="secondary"
                        tone="neutral"
                        type="button"
                        :as="Link"
                        href="/stock-adjustments?import=true"
                    >
                        <Upload class="size-4" />
                        Import opening stock
                    </Button>
                    <Button v-if="can('items.import')" variant="secondary" tone="neutral" type="button" @click="openImport">
                        <Upload class="size-4" />
                        Bulk import (CSV)
                    </Button>
                </div>
            </div>

            <!-- Inactive tab informative banner -->
            <div
                v-if="activeTab === 'inactive'"
                class="mb-3 flex items-center gap-2 border-[1.5px] border-border bg-bg-subtle px-3 py-2.5 text-xs text-text-muted"
            >
                <Info class="size-4 shrink-0 text-text-faint" />
                <span>Inactive items are hidden from sales, purchase, and stock entry forms. Historical reports and ledger data remain preserved.</span>
            </div>

            <div v-if="items.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No items yet</p>
                <p v-if="can('items.create')" class="text-xs text-text-muted">Add your first item, or bulk import a CSV, and it will be listed here.</p>
                <Button v-if="can('items.create')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New item
                </Button>
            </div>
            <DataTable
                v-else
                :columns="columns"
                :data="displayedItems"
                :page-size="10"
                :empty-message="
                    search.trim() !== ''
                        ? 'No items match your search'
                        : activeTab === 'active' ? 'No active items' : 'No inactive items'
                "
            />
        </Card>

        <ItemsIndexFormModal
            ref="formModal"
            :categories="categories"
            :subcategories="subcategories"
            :brands="brands"
            :stock-by-item="stockByItem"
            :posting-accounts="postingAccounts"
            :inventory-classes="inventoryClasses"
        />
        <ItemsIndexImportModal ref="importModal" />
        <ItemsIndexUnitsModal ref="unitsModal" :items="items" />
        <ItemsIndexBarcodeModal ref="barcodeModal" />
    </div>
</template>
