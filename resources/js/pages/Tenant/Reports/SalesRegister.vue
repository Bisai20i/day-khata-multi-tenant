<script setup>
import { computed, h, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Button from '@/components/ui/Button.vue';
import DataTable from '@/components/ui/DataTable.vue';
import PaginatorNav from '@/components/ui/PaginatorNav.vue';
import Label from '@/components/ui/Label.vue';
import { FileCode, FileSpreadsheet, FileText } from '@lucide/vue';
import { formatMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchReportFilter } from '@/composables/useBranchReportFilter';
import { useBranchLabel } from '@/composables/useBranchLabel';
import BranchReportFilter from '@/components/branch/BranchReportFilter.vue';
import BranchReportNotes from '@/components/branch/BranchReportNotes.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    sales: { type: Array, default: () => [] },
    // `sales` holds the current page only; `totals` covers the whole filtered range.
    pagination: {
        type: Object,
        default: () => ({ current_page: 1, last_page: 1, per_page: 25, from: null, to: null, total: 0, prev_page_url: null, next_page_url: null }),
    },
    totals: {
        type: Object,
        default: () => ({ taxable_amount: '0.00', nontaxable_amount: '0.00', vat_amount: '0.00', total: '0.00' }),
    },
    customers: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    from: { type: String, required: true },
    to: { type: String, required: true },
    customerId: { type: [Number, null], default: null },
    storeId: { type: [Number, null], default: null },
    paymentMode: { type: [String, null], default: null },
    search: { type: String, default: '' },
    // Branch filter; null when the company has no branches.
    branchReport: { type: [Object, null], default: null },
});

useLayoutChrome('Sales Register');

const { can } = usePermissions();

const from = ref(props.from);
const to = ref(props.to);
const customerId = ref(props.customerId);
const storeId = ref(props.storeId);
const paymentMode = ref(props.paymentMode);
const search = ref(props.search);
const perPage = ref(props.pagination.per_page);

// The inputs follow whatever the server actually applied. `pagination` is new
// on every visit, so the watch also covers page links and the back button;
// applyFilter() calls this itself too.
function syncInputs() {
    from.value = props.from;
    to.value = props.to;
    customerId.value = props.customerId;
    storeId.value = props.storeId;
    paymentMode.value = props.paymentMode;
    search.value = props.search;
    perPage.value = props.pagination.per_page;
}

watch(() => [props.from, props.to, props.customerId, props.storeId, props.paymentMode, props.search, props.pagination], syncInputs);

const perPageOptions = [25, 50, 100].map((size) => ({ value: size, label: String(size) }));

const branchFilter = useBranchReportFilter(() => props.branchReport);
const { label: branchWord } = useBranchLabel();

const customerOptions = computed(() => [
    { value: null, label: 'All customers' },
    ...props.customers.map((customer) => ({ value: customer.id, label: customer.name })),
]);

const storeOptions = computed(() => [
    { value: null, label: 'All stores' },
    ...props.stores.map((store) => ({ value: store.id, label: store.name })),
]);

const paymentModeOptions = [
    { value: null, label: 'All payment modes' },
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
    { value: 'partial', label: 'Partial' },
    { value: 'credit', label: 'Credit' },
];

// BS first, AD beside it - the same order every printed document uses.
const rangeLabel = computed(
    () => `BS ${formatBsDate(props.from)} to ${formatBsDate(props.to)} (AD ${props.from} to ${props.to})`,
);

const isLoading = ref(false);

const hasActiveFilter = computed(() => customerId.value !== null || storeId.value !== null || paymentMode.value !== null || search.value !== '');

function resetFilters() {
    customerId.value = null;
    storeId.value = null;
    paymentMode.value = null;
    search.value = '';
    applyFilter();
}

// No `page` here: any change of filter or page size starts again at page 1.
function applyFilter() {
    router.get(
        window.location.pathname,
        {
            from: from.value,
            to: to.value,
            customer_id: customerId.value ?? undefined,
            store_id: storeId.value ?? undefined,
            payment_mode: paymentMode.value ?? undefined,
            search: search.value || undefined,
            per_page: perPage.value,
            ...branchFilter.toQuery(),
        },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (isLoading.value = true),
            onSuccess: syncInputs,
            onError: syncInputs,
            onFinish: () => (isLoading.value = false),
        },
    );
}

function changePerPage(size) {
    perPage.value = size;
    applyFilter();
}

// Built from the applied props (what the server rendered), never the unsaved
// inputs, so the file matches the applied filters. A download covers the whole
// range, so no page or per_page.
const exportUrl = computed(() => {
    const params = new URLSearchParams({ from: props.from, to: props.to });
    if (props.customerId) {
        params.set('customer_id', String(props.customerId));
    }
    if (props.storeId) {
        params.set('store_id', String(props.storeId));
    }
    if (props.paymentMode) {
        params.set('payment_mode', props.paymentMode);
    }
    if (props.search) {
        params.set('search', props.search);
    }
    branchFilter.appendTo(params);

    return `/reports/sales-register/export?${params.toString()}`;
});
const pdfUrl = computed(() => exportUrl.value.replace('/export?', '/pdf?'));
const xmlUrl = computed(() => exportUrl.value.replace('/export?', '/xml?'));

const invoiceTypeLabels ={ full: 'Full', abbreviated: 'Abbreviated', pan: 'PAN' };
const paymentModeLabels = { cash: 'Cash', bank: 'Bank', partial: 'Partial', credit: 'Credit' };

// A cancelled invoice is still listed here (audit trail), but it is not part
// of the total below, so every cell in its row is struck through and greyed
// out - a user who exports/eyeballs the table can never mistake "listed" for
// "included in the total" (audit T15-13).
function cellClasses(row) {
    return row.original.status === 'cancelled' ? 'text-text-faint line-through decoration-1' : '';
}

const baseColumns = [
    { id: 'date', header: 'Date (BS)', numeric: false, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatBsDate(row.original.date)) },
    { accessorKey: 'date', header: 'Date (AD)', enableSorting: false, cell: ({ row }) => h('span', { class: cellClasses(row) }, row.original.date) },
    // The stored invoice number (C7), never rebuilt from the current prefix.
    { id: 'invoice_number', header: 'Invoice #', numeric: false, cell: ({ row }) => h('span', { class: cellClasses(row) }, row.original.invoice_number ?? '-') },
    { id: 'chalani_number', header: 'Chalani No', numeric: false, cell: ({ row }) => h('span', { class: cellClasses(row) }, row.original.chalani_number ?? '-') },
    {
        id: 'invoice_type',
        header: 'Type',
        numeric: false,
        cell: ({ row }) => h('span', { class: cellClasses(row) }, invoiceTypeLabels[row.original.invoice_type] ?? row.original.invoice_type),
    },
    { id: 'customer', header: 'Customer', numeric: false, cell: ({ row }) => h('span', { class: cellClasses(row) }, row.original.customer ?? '-') },
    { id: 'subtotal', header: 'Sub Total', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.subtotal)) },
    { id: 'nontaxable_amount', header: 'Non-Taxable', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.nontaxable_amount)) },
    { id: 'taxable_amount', header: 'Taxable', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.taxable_amount)) },
    { id: 'vat_amount', header: 'VAT', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.vat_amount)) },
    { id: 'round_off', header: 'Round Off', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.round_off ?? '0.00')) },
    { id: 'total', header: 'Total amount', numeric: true, cell: ({ row }) => h('span', { class: cellClasses(row) }, formatMoney(row.original.total)) },
    {
        id: 'payment_mode',
        header: 'Payment',
        numeric: false,
        cell: ({ row }) => h('span', { class: cellClasses(row) }, paymentModeLabels[row.original.payment_mode] ?? row.original.payment_mode),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(
                'span',
                { class: row.original.status === 'cancelled' ? 'text-danger font-semibold line-through decoration-1' : 'text-success font-semibold' },
                row.original.status === 'cancelled' ? 'Cancelled' : 'Posted',
            ),
    },
];

// The branch column exists only for a multi-branch company, after the invoice number.
const columns = computed(() => {
    if (!props.branchReport) {
        return baseColumns;
    }

    const branchColumn = {
        id: 'branch',
        header: branchWord(),
        numeric: false,
        cell: ({ row }) => h('span', { class: cellClasses(row) }, row.original.branch ?? '-'),
    };
    const at = baseColumns.findIndex((column) => column.id === 'invoice_number') + 1;

    return [...baseColumns.slice(0, at), branchColumn, ...baseColumns.slice(at)];
});
</script>

<template>
    <div>
        <PageHeader title="Sales Register" description="Sales Register: every sales invoice in the period with taxable amount, VAT and total, in date order.">
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                id-prefix="sales-register"
                hide-label
                @change="applyFilter"
            />
            <Button v-if="can('sales_reports.export')" as="a" :href="exportUrl" variant="secondary" tone="purple">
                <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                Export to Excel
            </Button>
            <Button v-if="can('sales_reports.export')" as="a" :href="pdfUrl" target="_blank" variant="secondary" tone="purple">
                <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                PDF
            </Button>
            <Button v-if="can('sales_reports.export')" as="a" :href="xmlUrl" variant="secondary" tone="purple">
                <FileCode class="h-[14px] w-[14px]" aria-hidden="true" />
                XML
            </Button>
        </PageHeader>

        <p class="mb-4 text-[12.5px] text-text-muted">Showing report for {{ rangeLabel }}</p>

        <Card variant="panel" class="mb-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <Label class="mb-1">From date (BS)</Label>
                    <NepaliDateInput v-model="from" />
                </div>
                <div>
                    <Label class="mb-1">To date (BS)</Label>
                    <NepaliDateInput v-model="to" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Customer</Label>
                    <Select v-model="customerId" :options="customerOptions" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Store</Label>
                    <Select v-model="storeId" :options="storeOptions" />
                </div>
                <div class="w-48">
                    <Label class="mb-1">Payment mode</Label>
                    <Select v-model="paymentMode" :options="paymentModeOptions" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Search</Label>
                    <Input v-model="search" placeholder="Invoice #, chalani # or customer..." @keydown.enter.prevent="applyFilter" />
                </div>
                <Button variant="primary" tone="purple" :loading="isLoading" @click="applyFilter">Generate report</Button>
                <Button v-if="hasActiveFilter" variant="secondary" tone="purple" :disabled="isLoading" @click="resetFilters">Reset</Button>
            </div>
            <BranchReportNotes v-if="branchReport" :report="branchReport" hide-label />
        </Card>

        <Card variant="panel">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2 text-xs text-text-muted">
                    <span>Show</span>
                    <div class="w-20">
                        <Select :model-value="perPage" :options="perPageOptions" @update:model-value="changePerPage" />
                    </div>
                    <span>records</span>
                </div>
                <p v-if="sales.length > 0" class="text-xs text-text-muted" aria-live="polite">
                    Showing {{ pagination.from }}-{{ pagination.to }} of {{ pagination.total }}
                </p>
            </div>

            <DataTable
                :columns="columns"
                :data="sales"
                :page-size="pagination.per_page"
                hide-pagination
                empty-message="No records for this period or filter. Try widening the date range."
            />

            <PaginatorNav :paginator="{ ...pagination, data: sales }" label="Sales Register pages" />

            <div class="mt-3 flex flex-wrap items-center justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div class="font-bold text-text-strong">Total</div>
                <div><span class="text-text-muted">Sub Total:</span> <span class="font-semibold">{{ formatMoney(totals.subtotal) }}</span></div>
                <div><span class="text-text-muted">Non-Taxable:</span> <span class="font-semibold">{{ formatMoney(totals.nontaxable_amount) }}</span></div>
                <div><span class="text-text-muted">Taxable:</span> <span class="font-semibold">{{ formatMoney(totals.taxable_amount) }}</span></div>
                <div><span class="text-text-muted">VAT:</span> <span class="font-semibold">{{ formatMoney(totals.vat_amount) }}</span></div>
                <div><span class="text-text-muted">Round Off:</span> <span class="font-semibold">{{ formatMoney(totals.round_off ?? '0.00') }}</span></div>
                <div><span class="text-text-muted">Total amount:</span> <span class="font-bold text-primary">{{ formatMoney(totals.total) }}</span></div>
            </div>

            <p class="mt-3 text-[11.5px] text-text-faint">
                Cancelled invoices are shown struck through above for the audit trail; the total below covers
                posted invoices only and never includes them.
            </p>
        </Card>
    </div>
</template>
