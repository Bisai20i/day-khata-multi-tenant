<script setup>
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Ban, ChevronDown, ChevronUp, ChevronsUpDown, Download, Eye, Pencil, Plus, Printer, Search, SlidersHorizontal, X } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import PurchaseStatusCell from '@/components/purchases/PurchaseStatusCell.vue';
import PurchaseViewModal from '@/components/purchases/PurchaseViewModal.vue';
import Modal from '@/components/ui/Modal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Combobox from '@/components/ui/Combobox.vue';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import Label from '@/components/ui/Label.vue';
import { useToast } from '@/composables/useToast';
import { formatMoney, isZeroMoney, parseMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import Create from './Create.vue';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear } = useOpenFiscalYear();

const props = defineProps({
    purchases: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    filters: {
        type: Object,
        default: () => ({ from: null, to: null, supplier_id: null, search: null, sort: 'date', sort_dir: 'desc' }),
    },
    // Exact SQL sums over the whole filtered set, computed server-side
    // (PurchaseController::filteredTotals()) - never a page's worth of
    // client-side addition (item 8, "totals row").
    totals: {
        type: Object,
        default: () => ({ taxable_amount: '0.00', nontaxable_amount: '0.00', vat_amount: '0.00', round_off: '0.00', total: '0.00' }),
    },
    suppliers: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    // For Create.vue's quick add-item modal (item 9).
    itemCategories: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    tdsAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    settings: { type: Object, default: () => ({}) },
    correctionFiscalYear: { type: Object, default: null },
    // Cancel is admin-only at the route; hide the button for everyone else.
    canCancel: { type: Boolean, default: false },
    // purchases.edit, from the server like canCancel; the row action also needs a
    // posted bill. The edit page itself still refuses a bill that cannot be edited.
    canEdit: { type: Boolean, default: false },
    // Set only on /purchases/{id}/edit (PurchaseController::edit()): the posted
    // bill the form opens on, in edit mode. Absent on the plain list.
    editingPurchase: { type: Object, default: null },
    // Branch picker of the create form (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    areas: { type: Array, default: () => [] },
    // Active projects for the create form's optional project picker.
    projects: { type: Array, default: () => [] },
});

// Plan 12, BR12: a branch column only for a multi-branch company viewing all
// branches; the server narrows the list (and totals, export) to the switcher.
const { branchColumns } = useBranchListColumn();

const supplierOptions = computed(() => props.suppliers.map((supplier) => ({ value: supplier.id, label: supplier.name })));

const filterState = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    supplier_id: props.filters.supplier_id ?? null,
    // Supplier bill number search - matched server-side against the number
    // printed on the supplier's own bill.
    search: props.filters.search ?? '',
});
const filtering = ref(false);

// The Round Off sum only earns a cell once some bill in the filtered set has
// one, so tenants without the feature see the same totals row as before.
const hasRoundOffTotal = computed(() => {
    const parsed = props.totals.round_off == null ? null : parseMoney(props.totals.round_off);

    return parsed !== null && parsed.ok && !isZeroMoney(parsed.value);
});

/**
 * Sorting is server-side, over the whole filtered set: the table's own
 * header sort would only reorder the 25 rows of the current page, which on a
 * list this long reads as a wrong answer. Mirrors Sales/Index.vue.
 */
const sortableColumns = { date: 'date', bill_number: 'bill_number', total: 'total' };

const sortState = reactive({
    sort: props.filters.sort ?? 'date',
    sort_dir: props.filters.sort_dir ?? 'desc',
});

function queryParams(overrides = {}) {
    return {
        from: filterState.from || undefined,
        to: filterState.to || undefined,
        supplier_id: filterState.supplier_id || undefined,
        search: filterState.search || undefined,
        sort: sortState.sort || undefined,
        sort_dir: sortState.sort_dir || undefined,
        ...overrides,
    };
}

function reload() {
    router.get(window.location.pathname, queryParams(), {
        preserveState: true,
        preserveScroll: true,
        onStart: () => (filtering.value = true),
        onFinish: () => (filtering.value = false),
    });
}

function applyFilters() {
    reload();
}

// Clicking the column you are already sorted by flips the direction, the way
// a sortable table header behaves.
function sortBy(column) {
    if (sortState.sort === column) {
        sortState.sort_dir = sortState.sort_dir === 'asc' ? 'desc' : 'asc';
    } else {
        sortState.sort = column;
        sortState.sort_dir = column === 'date' ? 'desc' : 'asc';
    }

    reload();
}

/**
 * Column header for a server-sorted column: a button, so the sort is reachable
 * by keyboard, with the arrow only lit on the column currently sorted by.
 */
function sortableHeader(columnId, label) {
    const sortKey = sortableColumns[columnId];

    return () => {
        const active = sortState.sort === sortKey;
        const Icon = !active ? ChevronsUpDown : sortState.sort_dir === 'asc' ? ChevronUp : ChevronDown;

        return h(
            'button',
            {
                type: 'button',
                class: `inline-flex cursor-pointer items-center gap-1 uppercase transition-colors duration-150 hover:text-text-strong focus-visible:outline-2 focus-visible:outline-primary ${active ? 'text-text-strong' : ''}`,
                'aria-label': `Sort by ${label}`,
                onClick: () => sortBy(sortKey),
            },
            [label, h(Icon, { class: `h-3 w-3 shrink-0 ${active ? 'text-primary' : 'text-text-faint'}` })],
        );
    };
}

const showFilters = ref(false);

const activeFilterChips = computed(() => {
    const chips = [];

    if (props.filters.from) chips.push({ key: 'from', label: `From ${formatBsDate(props.filters.from)}` });
    if (props.filters.to) chips.push({ key: 'to', label: `To ${formatBsDate(props.filters.to)}` });
    if (props.filters.supplier_id) {
        const supplier = props.suppliers.find((s) => s.id === Number(props.filters.supplier_id));
        chips.push({ key: 'supplier_id', label: supplier?.name ?? 'Supplier' });
    }
    if (props.filters.search) chips.push({ key: 'search', label: `Bill "${props.filters.search}"` });

    return chips;
});

function removeFilter(key) {
    filterState[key] = key === 'supplier_id' ? null : '';
    reload();
}

function clearFilters() {
    filterState.from = '';
    filterState.to = '';
    filterState.supplier_id = null;
    filterState.search = '';
    sortState.sort = 'date';
    sortState.sort_dir = 'desc';
    router.get(
        window.location.pathname,
        {},
        { preserveState: true, preserveScroll: true, onStart: () => (filtering.value = true), onFinish: () => (filtering.value = false) },
    );
}

const hasActiveFilters = computed(
    () => !!(props.filters.from || props.filters.to || props.filters.supplier_id || props.filters.search),
);

// The export covers the same filtered and searched set the page is showing,
// all rows and not just this page (item 8, PurchaseController::export()).
function exportUrl(format) {
    const params = new URLSearchParams();

    for (const [key, value] of Object.entries(queryParams())) {
        if (value !== undefined && value !== null && value !== '') params.append(key, value);
    }
    params.append('format', format);

    return `/purchases/export?${params.toString()}`;
}

// Prints the currently visible list via the browser's own print dialog -
// per-purchase copies (Actions column) stay a separate concern.
function printList() {
    window.print();
}

const page = usePage();
const { toast } = useToast();
useLayoutChrome('Purchases');

// UI mirrors of routes/tenant-purchase.php (cancel comes from the server's
// canCancel prop); each route still enforces its own key.
const { can } = usePermissions();
const canCreatePurchase = computed(() => can('purchases.create'));
const canPrintPurchase = computed(() => can('purchases.print'));
const canViewPurchase = computed(() => can('purchases.view'));
const canExportPurchases = computed(() => can('purchases.export'));

// Store/cancel both redirect back to this same route + component, which
// Inertia re-renders in place without an onMounted re-run - watch flash
// status instead (same pattern as Sales/Index.vue).
// The flash object itself is watched (a fresh one arrives with every response),
// not its text: cancelling two purchases in a row, or saving twice with "Add
// another", flashes the very same string, which alone would not toast again.
watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.status) toast({ message: flash.status, variant: 'success' });
    },
    { immediate: true },
);

const showCreateForm = ref(false);

const viewingPurchase = ref(null);

function openView(purchase) {
    viewingPurchase.value = purchase;
}

function onViewOpenChange(value) {
    if (!value) {
        viewingPurchase.value = null;
        try {
            const url = new URL(window.location.href);
            if (url.searchParams.has('view')) {
                url.searchParams.delete('view');
                window.history.replaceState({}, '', url.toString());
            }
        } catch {
            // Ignore URL mutation errors
        }
    }
}

onMounted(() => {
    // ?view=<id> (from the show route's redirect) auto-opens the details.
    try {
        const viewId = new URLSearchParams(window.location.search).get('view');
        if (viewId && canViewPurchase.value) {
            const target = props.purchases?.data?.find((p) => p.id === Number(viewId));
            if (target) viewingPurchase.value = target;
        }
    } catch {
        // Ignore URL parsing errors
    }
});

// Re-pulls only the create form's option props so records added elsewhere
// appear without a manual reload; never blocks the form from opening.
let refreshingCreateOptions = false;
function refreshCreateOptions() {
    if (refreshingCreateOptions) return;
    refreshingCreateOptions = true;
    router.reload({
        only: ['suppliers', 'areas', 'items', 'itemCategories', 'bankAccounts', 'tdsAccounts', 'stores', 'projects', 'settings', 'correctionFiscalYear', 'branchOptions', 'defaultBranchId'],
        preserveScroll: true,
        onFinish: () => {
            refreshingCreateOptions = false;
        },
    });
}

function openCreateForm() {
    if (!hasOpenFiscalYear.value || !canCreatePurchase.value) return;
    showCreateForm.value = true;
    refreshCreateOptions();
}

function closeCreateForm() {
    showCreateForm.value = false;
}

// The form is open for a new bill (the button) or for an edit (the page URL
// carries the bill, so a reload or a shared link lands on the same form).
const formOpen = computed(() => showCreateForm.value || props.editingPurchase !== null);

// Cancelling an edit leaves /purchases/{id}/edit for the list, so the URL does
// not keep pointing at a form that is no longer on screen.
function cancelForm() {
    closeCreateForm();
    if (props.editingPurchase !== null) {
        router.visit('/purchases');
    }
}

// A blocked edit bounces here with the reasons (PurchaseController::edit()).
const editBlockedReasons = computed(() => {
    const reasons = page.props.errors?.purchase;

    return reasons ? [].concat(reasons) : [];
});

const paymentModeLabels = {
    cash: 'Cash',
    bank: 'Bank',
    partial: 'Partial',
    credit: 'Credit',
};

const cancelling = ref(null);
const reasonForm = useForm({ reason: '' });

function openCancel(purchase) {
    cancelling.value = purchase;
    reasonForm.reset();
    reasonForm.clearErrors();
}

function onCancelModalOpenChange(value) {
    if (!value) cancelling.value = null;
}

function submitCancel() {
    reasonForm.post(`/purchases/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
        },
    });
}

function itemSummary(purchase) {
    return purchase.lines.map((line) => line.item?.name).filter(Boolean).join(', ');
}

// Amounts are the stored server values run through the shared Indian-grouping
// formatter, never a client recomputation (CONTRACTS C8).
const columns = [
    {
        id: 'date',
        header: sortableHeader('date', 'Date (BS)'),
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.date),
    },
    {
        // Our own number for the bill, stored at posting (flags G-18).
        id: 'purchase_number',
        header: 'Purchase #',
        numeric: false,
        cell: ({ row }) =>
            row.original.edit_count > 0
                ? h('div', [
                      h('span', row.original.purchase_number ?? '-'),
                      h('span', { class: 'block text-xs text-text-muted', title: `Edited ${row.original.edit_count} time(s) after posting` }, 'Edited'),
                  ])
                : row.original.purchase_number ?? '-',
    },
    {
        id: 'bill_number',
        header: sortableHeader('bill_number', 'Supplier bill #'),
        numeric: false,
        cell: ({ row }) => row.original.bill_number ?? '-',
    },
    {
        id: 'supplier',
        header: 'Supplier',
        numeric: false,
        // The bill's project, if any, reads as a muted second line.
        cell: ({ row }) =>
            row.original.project
                ? h('div', [
                      h('span', row.original.supplier?.name ?? '-'),
                      h('span', { class: 'block text-xs text-text-muted' }, `Project: ${row.original.project.code} - ${row.original.project.name}`),
                  ])
                : row.original.supplier?.name ?? '-',
    },
    ...branchColumns(),
    {
        id: 'items',
        header: 'Items',
        numeric: false,
        cell: ({ row }) =>
            h('span', { class: 'block max-w-[260px] truncate', title: itemSummary(row.original) }, itemSummary(row.original) || '-'),
    },
    {
        id: 'payment_mode',
        header: 'Payment',
        numeric: false,
        cell: ({ row }) => paymentModeLabels[row.original.payment_mode] ?? row.original.payment_mode,
    },
    {
        id: 'total',
        header: sortableHeader('total', 'Total'),
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.total),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) => h(PurchaseStatusCell, { document: row.original }),
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            h('div', { class: 'flex items-center gap-1' }, [
                canViewPurchase.value
                    ? h(Tooltip, { label: 'View purchase' }, () =>
                          h(
                              'button',
                              {
                                  type: 'button',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                  'aria-label': 'View purchase',
                                  onClick: () => openView(row.original),
                              },
                              [h(Eye, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
                canPrintPurchase.value
                    ? h(Tooltip, { label: 'Print purchase' }, () =>
                          h(
                              'a',
                              {
                                  href: `/purchases/${row.original.id}/print`,
                                  target: '_blank',
                                  rel: 'noopener',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                  'aria-label': `Print purchase from ${row.original.supplier?.name ?? 'supplier'}`,
                              },
                              [h(Printer, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
                props.canEdit && row.original.status === 'posted'
                    ? h(Tooltip, { label: 'Edit purchase' }, () =>
                          h(
                              Link,
                              {
                                  href: `/purchases/${row.original.id}/edit`,
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                  'aria-label': `Edit purchase from ${row.original.supplier?.name ?? 'supplier'}`,
                              },
                              () => [h(Pencil, { class: 'h-[13px] w-[13px]', 'aria-hidden': 'true' })],
                          ),
                      )
                    : null,
                props.canCancel && row.original.status === 'posted'
                    ? h(Tooltip, { label: 'Cancel purchase (posts reversing entry)' }, () =>
                          h(
                              'button',
                              {
                                  type: 'button',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-danger-bg hover:text-danger',
                                  'aria-label': `Cancel purchase from ${row.original.supplier?.name ?? 'supplier'}`,
                                  onClick: () => openCancel(row.original),
                              },
                              [h(Ban, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
            ]),
    },
];
</script>

<template>
    <div class="flex min-h-full flex-col">
        <template v-if="formOpen">
            <Create
                :key="editingPurchase?.id ?? 'new'"
                :editing="editingPurchase"
                :suppliers="suppliers"
                :items="items"
                :item-categories="itemCategories"
                :bank-accounts="bankAccounts"
                :tds-accounts="tdsAccounts"
                :stores="stores"
                :settings="settings"
                :correction-fiscal-year="correctionFiscalYear"
                :branch-options="branchOptions"
                :default-branch-id="defaultBranchId"
                :areas="areas"
                :projects="projects"
                @cancel="cancelForm"
                @posted="closeCreateForm"
            />
        </template>

        <template v-else>
            <PageHeader title="Purchases" description="Bills received from suppliers. Filter, print or export them, and cancel a purchase posted in error.">
                <Button v-if="hasOpenFiscalYear && canCreatePurchase" variant="primary" tone="purple" @click="openCreateForm">
                    <Plus class="size-4" aria-hidden="true" />
                    New purchase
                </Button>
            </PageHeader>

            <div v-if="editBlockedReasons.length" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                <p class="font-semibold">This purchase cannot be edited.</p>
                <p v-for="reason in editBlockedReasons" :key="reason">{{ reason }}</p>
            </div>

            <Card variant="panel" class="mb-4 bg-white">
                <div class="flex items-center justify-between gap-2 md:hidden">
                    <Button variant="secondary" tone="neutral" type="button" :aria-expanded="showFilters" @click="showFilters = !showFilters">
                        <SlidersHorizontal class="size-4" />
                        Filters
                        <span v-if="activeFilterChips.length" class="bg-bg-muted px-1.5 text-[11px] text-text-strong">{{ activeFilterChips.length }}</span>
                    </Button>
                </div>
                <div :class="[showFilters ? 'mt-3 flex' : 'hidden', 'flex-wrap items-end gap-3 md:mt-0 md:flex']">
                    <div class="min-w-[160px]">
                        <Label class="mb-1">From date (BS)</Label>
                        <NepaliDateInput v-model="filterState.from" />
                    </div>
                    <div class="min-w-[160px]">
                        <Label class="mb-1">To date (BS)</Label>
                        <NepaliDateInput v-model="filterState.to" />
                    </div>
                    <div class="min-w-[220px]">
                        <Label class="mb-1">Supplier</Label>
                        <Combobox v-model="filterState.supplier_id" @update:model-value="applyFilters" :options="supplierOptions" placeholder="All suppliers" />
                    </div>
                    <div class="min-w-[200px] flex-1">
                        <Label class="mb-1">Supplier bill #</Label>
                        <div class="relative">
                            <Search class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-faint" />
                            <Input v-model="filterState.search" type="text" placeholder="Search supplier bill number" class="pl-8" @keydown.enter.prevent="applyFilters" />
                        </div>
                    </div>
                    <Button variant="secondary" tone="neutral" :loading="filtering" @click="applyFilters">
                        <Search class="size-4" />
                        Filter
                    </Button>
                </div>
                <div v-if="activeFilterChips.length" class="mt-3 flex flex-wrap items-center gap-2 border-t border-border pt-3">
                    <button
                        v-for="chip in activeFilterChips"
                        :key="chip.key"
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-1 border-[1.5px] border-border bg-bg-subtle px-2 py-1 text-xs font-semibold text-text-base transition-colors duration-150 hover:bg-bg-muted focus-visible:outline-2 focus-visible:outline-primary"
                        :aria-label="`Remove filter: ${chip.label}`"
                        @click="removeFilter(chip.key)"
                    >
                        {{ chip.label }}
                        <X class="size-3 text-text-muted" />
                    </button>
                    <button type="button" class="cursor-pointer text-xs font-semibold text-primary hover:underline focus-visible:outline-2 focus-visible:outline-primary" @click="clearFilters">
                        Clear all
                    </button>
                </div>
            </Card>

            <Card variant="panel" class="bg-white">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <p v-if="purchases.data.length > 0" class="text-xs text-text-muted" aria-live="polite">Showing {{ purchases.from }}–{{ purchases.to }} of {{ purchases.total }}</p>
                    <div class="ml-auto flex items-center gap-2">
                        <Button variant="secondary" tone="neutral" type="button" @click="printList">
                            <Printer class="size-4" />
                            Print
                        </Button>
                        <DropdownMenu v-if="canExportPurchases" align="end">
                            <template #trigger>
                                <Button variant="secondary" tone="neutral" type="button">
                                    <Download class="size-4" />
                                    Export
                                    <ChevronDown class="size-3.5" />
                                </Button>
                            </template>
                            <DropdownMenuItem as="a" :href="exportUrl('csv')">CSV</DropdownMenuItem>
                            <DropdownMenuItem as="a" :href="exportUrl('xlsx')">Excel</DropdownMenuItem>
                        </DropdownMenu>
                    </div>
                </div>

                <div v-if="purchases.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <template v-if="hasActiveFilters">
                        <p class="text-sm font-semibold text-text-strong">No purchases match these filters</p>
                        <Button variant="secondary" tone="neutral" @click="clearFilters">
                            <X class="size-4" />
                            Clear filters
                        </Button>
                    </template>
                    <template v-else>
                        <p class="text-sm font-semibold text-text-strong">No purchases yet</p>
                        <p v-if="hasOpenFiscalYear && canCreatePurchase" class="text-xs text-text-muted">Record the first bill you received from a supplier and it will be listed here.</p>
                        <Button v-if="hasOpenFiscalYear && canCreatePurchase" variant="primary" tone="purple" @click="openCreateForm">
                            <Plus class="size-4" aria-hidden="true" />
                            New purchase
                        </Button>
                    </template>
                </div>
                <DataTable v-else :columns="columns" :data="purchases.data" :page-size="Math.max(purchases.data.length, 1)" empty-message="No purchases" />

                <!-- Server-computed SQL sums for the whole filtered set, not
                     just this page (item 8, "totals row"). -->
                <div
                    class="mt-3 grid grid-cols-2 gap-3 border-t-[1.5px] border-border pt-3 text-sm"
                    :class="hasRoundOffTotal ? 'sm:grid-cols-5' : 'sm:grid-cols-4'"
                >
                    <div>
                        <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Taxable (filtered)</p>
                        <p class="font-bold text-text-strong">{{ formatMoney(totals.taxable_amount) }}</p>
                    </div>
                    <div>
                        <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Non-taxable (filtered)</p>
                        <p class="font-bold text-text-strong">{{ formatMoney(totals.nontaxable_amount) }}</p>
                    </div>
                    <div>
                        <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">VAT (filtered)</p>
                        <p class="font-bold text-text-strong">{{ formatMoney(totals.vat_amount) }}</p>
                    </div>
                    <div v-if="hasRoundOffTotal">
                        <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Round off (filtered)</p>
                        <p class="font-bold text-text-strong">{{ formatMoney(totals.round_off) }}</p>
                    </div>
                    <div>
                        <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Total (filtered)</p>
                        <p class="font-bold text-text-strong">{{ formatMoney(totals.total) }}</p>
                    </div>
                </div>

                <nav v-if="purchases.data.length > 0 && purchases.last_page > 1" aria-label="Purchases pagination" class="mt-3 flex items-center justify-end gap-2">
                    <Link
                        v-if="purchases.prev_page_url"
                        :href="purchases.prev_page_url"
                        preserve-state
                        preserve-scroll
                        aria-label="Previous page"
                        class="inline-flex items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors duration-150 ease-out hover:border-primary hover:text-primary"
                    >
                        Previous
                    </Link>
                    <span v-else aria-disabled="true" class="inline-flex cursor-not-allowed items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-faint opacity-40">Previous</span>
                    <span class="text-xs text-text-muted" aria-current="page">Page {{ purchases.current_page }} of {{ purchases.last_page }}</span>
                    <Link
                        v-if="purchases.next_page_url"
                        :href="purchases.next_page_url"
                        preserve-state
                        preserve-scroll
                        aria-label="Next page"
                        class="inline-flex items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors duration-150 ease-out hover:border-primary hover:text-primary"
                    >
                        Next
                    </Link>
                    <span v-else aria-disabled="true" class="inline-flex cursor-not-allowed items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-faint opacity-40">Next</span>
                </nav>
            </Card>
        </template>

        <PurchaseViewModal
            :open="!!viewingPurchase"
            :purchase="viewingPurchase"
            @update:open="onViewOpenChange"
        />

        <Modal
            :open="!!cancelling"
            title="Cancel purchase"
            size="compact"
            @update:open="onCancelModalOpenChange"
        >
            <div v-if="cancelling" class="flex flex-col gap-4">
                <p class="text-sm text-text-muted">
                    Cancelling the purchase from {{ cancelling.supplier?.name }}
                    ({{ formatMoney(cancelling.total) }}) posts a reversing entry and reduces stock. This cannot be undone.
                </p>
                <div>
                    <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input v-model="reasonForm.reason" type="text" maxlength="500" placeholder="Reason for cancellation" required />
                    <p v-if="reasonForm.errors.reason" class="mt-1 text-sm text-danger">{{ reasonForm.errors.reason }}</p>
                </div>
            </div>

            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancelling = null">Keep purchase</Button>
                <Button variant="primary" tone="purple" type="button" :loading="reasonForm.processing" @click="submitCancel">
                    Cancel this purchase
                </Button>
            </template>
        </Modal>
    </div>
</template>
