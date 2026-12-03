<script setup>
import { computed, h, onMounted, reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Eye, Search, SlidersHorizontal, X } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import SaleViewModal from '@/components/sales/SaleViewModal.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { useBranchListColumn } from '@/composables/useBranchListColumn';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import { formatMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';

defineOptions({ layout: AppLayout });

useLayoutChrome('Cancelled Sales List');

const props = defineProps({
    sales: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    filters: {
        type: Object,
        default: () => ({ from: null, to: null, customer_id: null, search: null }),
    },
    customers: { type: Array, default: () => [] },
});

const { branchColumns } = useBranchListColumn();

const customerOptions = computed(() => props.customers.map((customer) => ({ value: customer.id, label: customer.name })));

const filterState = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    customer_id: props.filters.customer_id ?? null,
    search: props.filters.search ?? '',
});
const filtering = ref(false);
const showFilters = ref(false);

function queryParams() {
    return {
        from: filterState.from || undefined,
        to: filterState.to || undefined,
        customer_id: filterState.customer_id || undefined,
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

function removeFilter(key) {
    filterState[key] = key === 'customer_id' ? null : '';
    applyFilters();
}

function clearFilters() {
    filterState.from = '';
    filterState.to = '';
    filterState.customer_id = null;
    filterState.search = '';
    visit({});
}

const activeFilterChips = computed(() => {
    const chips = [];

    if (props.filters.from) chips.push({ key: 'from', label: `From ${formatBsDate(props.filters.from)}` });
    if (props.filters.to) chips.push({ key: 'to', label: `To ${formatBsDate(props.filters.to)}` });
    if (props.filters.customer_id) {
        const customer = props.customers.find((c) => c.id === Number(props.filters.customer_id));
        chips.push({ key: 'customer_id', label: customer?.name ?? 'Customer' });
    }
    if (props.filters.search) chips.push({ key: 'search', label: `Invoice "${props.filters.search}"` });

    return chips;
});

const hasActiveFilters = computed(() => activeFilterChips.value.length > 0);

const viewingSale = ref(null);

// ?view=<id> (from the show route's redirect) auto-opens the details.
onMounted(() => {
    const viewId = new URLSearchParams(window.location.search).get('view');
    if (viewId) {
        viewingSale.value = props.sales.data.find((row) => row.id === Number(viewId)) ?? null;
    }
});

const columns = [
    {
        id: 'date',
        header: 'Date (BS)',
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.date),
    },
    ...branchColumns(),
    {
        id: 'invoice_number',
        header: 'Invoice #',
        numeric: false,
        cell: ({ row }) => row.original.invoice_number ?? '-',
    },
    {
        id: 'customer',
        header: 'Customer',
        numeric: false,
        cell: ({ row }) => row.original.customer?.name ?? '-',
    },
    {
        id: 'total',
        header: 'Total',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.total),
    },
    {
        id: 'cancelled_at',
        header: 'Cancelled on (BS)',
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.cancelled_at) || '-',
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
            h(Tooltip, { label: 'View sale' }, () =>
                h(
                    'button',
                    {
                        type: 'button',
                        class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                        'aria-label': 'View sale',
                        onClick: () => (viewingSale.value = row.original),
                    },
                    [h(Eye, { class: 'h-[13px] w-[13px]' })],
                ),
            ),
    },
];
</script>

<template>
    <div class="flex min-h-full flex-col">
        <PageHeader title="Cancelled Sales List" description="Sales that were cancelled. This list is read-only.">
            <Link :href="'/sales'">
                <Button variant="secondary" tone="neutral" type="button">
                    <ArrowLeft class="size-4" />
                    Back to sales
                </Button>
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
                    <Label class="mb-1">Customer</Label>
                    <Combobox v-model="filterState.customer_id" :options="customerOptions" placeholder="All customers" @update:model-value="applyFilters" />
                </div>
                <div class="min-w-[200px] flex-1">
                    <Label class="mb-1">Invoice #</Label>
                    <div class="relative">
                        <Search class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-faint" />
                        <Input v-model="filterState.search" type="text" placeholder="Search invoice number" class="pl-8" @keydown.enter.prevent="applyFilters" />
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
            <p v-if="sales.data.length > 0" class="mb-3 text-xs text-text-muted" aria-live="polite">Showing {{ sales.from }}–{{ sales.to }} of {{ sales.total }}</p>

            <div v-if="sales.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <template v-if="hasActiveFilters">
                    <p class="text-sm font-semibold text-text-strong">No cancelled sales match these filters</p>
                    <Button variant="secondary" tone="neutral" @click="clearFilters">
                        <X class="size-4" />
                        Clear filters
                    </Button>
                </template>
                <p v-else class="text-sm font-semibold text-text-strong">No cancelled sales</p>
            </div>
            <DataTable v-else :columns="columns" :data="sales.data" :page-size="Math.max(sales.data.length, 1)" empty-message="No cancelled sales" />

            <nav v-if="sales.data.length > 0 && sales.last_page > 1" aria-label="Cancelled sales pagination" class="mt-3 flex items-center justify-end gap-2">
                <Link
                    v-if="sales.prev_page_url"
                    :href="sales.prev_page_url"
                    preserve-state
                    preserve-scroll
                    aria-label="Previous page"
                    class="inline-flex items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors duration-150 ease-out hover:border-primary hover:text-primary"
                >
                    Previous
                </Link>
                <span v-else aria-disabled="true" class="inline-flex cursor-not-allowed items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-faint opacity-40">Previous</span>
                <span class="text-xs text-text-muted" aria-current="page">Page {{ sales.current_page }} of {{ sales.last_page }}</span>
                <Link
                    v-if="sales.next_page_url"
                    :href="sales.next_page_url"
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

        <SaleViewModal :open="!!viewingSale" :sale="viewingSale" @update:open="(value) => !value && (viewingSale = null)" />
    </div>
</template>
