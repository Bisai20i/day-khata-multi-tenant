<script setup>
import { computed, h, onMounted, reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Eye, Search, SlidersHorizontal, X } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import PurchaseViewModal from '@/components/purchases/PurchaseViewModal.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const props = defineProps({
    purchases: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    filters: {
        type: Object,
        default: () => ({ from: null, to: null, supplier_id: null, search: null }),
    },
    suppliers: { type: Array, default: () => [] },
});

useLayoutChrome('Cancelled Purchase List');

const { branchColumns } = useBranchListColumn();

const supplierOptions = computed(() => props.suppliers.map((supplier) => ({ value: supplier.id, label: supplier.name })));

const filterState = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    supplier_id: props.filters.supplier_id ?? null,
    search: props.filters.search ?? '',
});
const filtering = ref(false);
const showFilters = ref(false);

function queryParams() {
    return {
        from: filterState.from || undefined,
        to: filterState.to || undefined,
        supplier_id: filterState.supplier_id || undefined,
        search: filterState.search || undefined,
    };
}

function visit(params) {
    router.get(window.location.pathname, params, {
        preserveState: true,
        preserveScroll: true,
        onStart: () => (filtering.value = true),
        onFinish: () => (filtering.value = false),
    });
}

function applyFilters() {
    visit(queryParams());
}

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

const hasActiveFilters = computed(() => activeFilterChips.value.length > 0);

function removeFilter(key) {
    filterState[key] = key === 'supplier_id' ? null : '';
    applyFilters();
}

function clearFilters() {
    filterState.from = '';
    filterState.to = '';
    filterState.supplier_id = null;
    filterState.search = '';
    visit({});
}

// Amounts are the stored server values run through the shared Indian-grouping
// formatter, never a client recomputation (CONTRACTS C8).
const viewingPurchase = ref(null);

// ?view=<id> (from the show route's redirect) auto-opens the details.
onMounted(() => {
    const viewId = new URLSearchParams(window.location.search).get('view');
    if (viewId) {
        viewingPurchase.value = props.purchases.data.find((row) => row.id === Number(viewId)) ?? null;
    }
});

const columns = [
    {
        id: 'date',
        header: 'Date (BS)',
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.date),
    },
    {
        id: 'bill_number',
        header: 'Supplier bill #',
        numeric: false,
        cell: ({ row }) => row.original.bill_number ?? '-',
    },
    {
        id: 'supplier',
        header: 'Supplier',
        numeric: false,
        cell: ({ row }) => row.original.supplier?.name ?? '-',
    },
    ...branchColumns(),
    {
        id: 'total',
        header: 'Total',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.total),
    },
    {
        id: 'cancelled_at',
        header: 'Cancelled at (BS)',
        numeric: false,
        cell: ({ row }) => (row.original.cancelled_at ? formatBsDate(row.original.cancelled_at) : '-'),
    },
    {
        id: 'cancelled_by',
        header: 'Cancelled by',
        numeric: false,
        cell: ({ row }) => row.original.canceller?.name ?? '-',
    },
    {
        id: 'cancel_reason',
        header: 'Reason',
        numeric: false,
        cell: ({ row }) => row.original.cancel_reason || '-',
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            h(Tooltip, { label: 'View purchase' }, () =>
                h(
                    'button',
                    {
                        type: 'button',
                        class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                        'aria-label': 'View purchase',
                        onClick: () => (viewingPurchase.value = row.original),
                    },
                    [h(Eye, { class: 'h-[13px] w-[13px]' })],
                ),
            ),
    },
];
</script>

<template>
    <div class="flex min-h-full flex-col">
        <PageHeader title="Cancelled Purchase List" description="Purchases that were cancelled. This list is read-only.">
            <Link
                href="/purchases"
                class="inline-flex items-center gap-1.5 border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors duration-150 ease-out hover:border-primary hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
            >
                <ArrowLeft class="size-4" aria-hidden="true" />
                Back to Purchases
            </Link>
        </PageHeader>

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
                    <Combobox v-model="filterState.supplier_id" :options="supplierOptions" placeholder="All suppliers" @update:model-value="applyFilters" />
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
            <p v-if="purchases.data.length > 0" class="mb-3 text-xs text-text-muted" aria-live="polite">Showing {{ purchases.from }}–{{ purchases.to }} of {{ purchases.total }}</p>

            <div v-if="purchases.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <template v-if="hasActiveFilters">
                    <p class="text-sm font-semibold text-text-strong">No cancelled purchases match these filters</p>
                    <Button variant="secondary" tone="neutral" @click="clearFilters">
                        <X class="size-4" />
                        Clear filters
                    </Button>
                </template>
                <template v-else>
                    <p class="text-sm font-semibold text-text-strong">No cancelled purchases</p>
                    <p class="text-xs text-text-muted">Purchases that are cancelled will be listed here.</p>
                </template>
            </div>
            <DataTable v-else :columns="columns" :data="purchases.data" :page-size="Math.max(purchases.data.length, 1)" empty-message="No cancelled purchases" />

            <nav v-if="purchases.data.length > 0 && purchases.last_page > 1" aria-label="Cancelled purchases pagination" class="mt-3 flex items-center justify-end gap-2">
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

        <PurchaseViewModal :open="!!viewingPurchase" :purchase="viewingPurchase" @update:open="(value) => !value && (viewingPurchase = null)" />
    </div>
</template>
