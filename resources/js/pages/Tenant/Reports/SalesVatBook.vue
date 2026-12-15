<script setup>
import { computed, h, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Button from '@/components/ui/Button.vue';
import DataTable from '@/components/ui/DataTable.vue';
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

const { can } = usePermissions();

const props = defineProps({
    rows: { type: Array, default: () => [] },
    totals: {
        type: Object,
        default: () => ({
            taxable_amount: '0.00',
            nontaxable_amount: '0.00',
            export_amount: '0.00',
            discount: '0.00',
            vat_amount: '0.00',
            capital_amount: '0.00',
            total: '0.00',
            count: 0,
        }),
    },
    stores: { type: Array, default: () => [] },
    from: { type: String, required: true },
    to: { type: String, required: true },
    storeId: { type: [Number, null], default: null },
    // Branch filter; null when the company has no branches.
    branchReport: { type: [Object, null], default: null },
});

useLayoutChrome('Sales VAT Book');

// Unsaved filter inputs; they follow the applied props after every visit.
const fromInput = ref(props.from);
const toInput = ref(props.to);
const storeIdInput = ref(props.storeId);

watch(
    () => [props.from, props.to, props.storeId],
    ([from, to, storeId]) => {
        fromInput.value = from;
        toInput.value = to;
        storeIdInput.value = storeId;
    },
);

const branchFilter = useBranchReportFilter(() => props.branchReport);
const { label: branchWord } = useBranchLabel();

const storeOptions = computed(() => [
    { value: null, label: 'All stores' },
    ...props.stores.map((store) => ({ value: store.id, label: store.name })),
]);

const rangeLabel = computed(
    () => `BS ${formatBsDate(props.from)} to ${formatBsDate(props.to)} (AD ${props.from} to ${props.to})`,
);

const isLoading = ref(false);

const hasActiveFilter = computed(() => props.storeId !== null || storeIdInput.value !== null);

function resetFilters() {
    storeIdInput.value = null;
    applyFilter();
}

function applyFilter() {
    router.get(
        window.location.pathname,
        { from: fromInput.value, to: toInput.value, store_id: storeIdInput.value ?? undefined, ...branchFilter.toQuery() },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (isLoading.value = true),
            onFinish: () => (isLoading.value = false),
        },
    );
}

// Built from the applied props (what the server rendered), never the unsaved
// inputs, so the file always matches the table on screen.
const exportUrl = computed(() => {
    const params = new URLSearchParams({ from: props.from, to: props.to });
    if (props.storeId) {
        params.set('store_id', String(props.storeId));
    }
    branchFilter.appendTo(params);

    return `/reports/sales-vat-book/export?${params.toString()}`;
});
const pdfUrl = computed(() => exportUrl.value.replace('/export?', '/pdf?'));
const xmlUrl = computed(() => exportUrl.value.replace('/export?', '/xml?'));

const typeLabels = { full: 'Full', abbreviated: 'Abbreviated', pan: 'PAN', capital: 'Capital' };

const baseColumns = [
    { accessorKey: 'sn', header: 'SN', numeric: true },
    { id: 'date_bs', header: 'Date (BS)', numeric: false, cell: ({ row }) => formatBsDate(row.original.date) },
    { accessorKey: 'date', header: 'Date (AD)' },
    { id: 'invoice_number', header: 'Invoice #', numeric: false, cell: ({ row }) => row.original.invoice_number ?? '-' },
    { id: 'buyer_name', header: 'Buyer', numeric: false, cell: ({ row }) => row.original.buyer_name ?? '-' },
    { id: 'buyer_pan', header: 'Buyer PAN', numeric: false, cell: ({ row }) => row.original.buyer_pan ?? '-' },
    {
        id: 'invoice_type',
        header: 'Type',
        numeric: false,
        cell: ({ row }) => typeLabels[row.original.invoice_type] ?? row.original.invoice_type,
    },
    {
        id: 'entry',
        header: 'Entry',
        numeric: false,
        cell: ({ row }) =>
            row.original.entry === 'cancelled'
                ? h('span', { class: 'text-danger font-semibold' }, 'Cancelled')
                : 'Issued',
    },
    { id: 'subtotal', header: 'Sub Total', numeric: true, cell: ({ row }) => formatMoney(row.original.subtotal) },
    { id: 'nontaxable_amount', header: 'Non-Taxable', numeric: true, cell: ({ row }) => formatMoney(row.original.nontaxable_amount) },
    { id: 'export_amount', header: 'Export Sales', numeric: true, cell: ({ row }) => formatMoney(row.original.export_amount ?? '0.00') },
    { id: 'discount', header: 'Discount', numeric: true, cell: ({ row }) => formatMoney(row.original.discount ?? '0.00') },
    { id: 'taxable_amount', header: 'Taxable amount', numeric: true, cell: ({ row }) => formatMoney(row.original.taxable_amount) },
    { id: 'vat_amount', header: 'VAT', numeric: true, cell: ({ row }) => formatMoney(row.original.vat_amount) },
    { id: 'capital_amount', header: 'Capital sales amount', numeric: true, cell: ({ row }) => formatMoney(row.original.capital_amount) },
    { id: 'round_off', header: 'Round Off', numeric: true, cell: ({ row }) => formatMoney(row.original.round_off ?? '0.00') },
    { id: 'total', header: 'Total amount', numeric: true, cell: ({ row }) => formatMoney(row.original.total) },
];

// The branch column exists only for a multi-branch company.
const columns = computed(() => {
    if (!props.branchReport) {
        return baseColumns;
    }

    const branchColumn = {
        id: 'branch',
        header: branchWord(),
        numeric: false,
        cell: ({ row }) => row.original.branch ?? '-',
    };
    const at = baseColumns.findIndex((column) => column.id === 'invoice_number') + 1;

    return [...baseColumns.slice(0, at), branchColumn, ...baseColumns.slice(at)];
});
</script>

<template>
    <div>
        <PageHeader title="Sales VAT Book" description="Sales VAT Book: VAT collected on each sale, formatted for the VAT return.">
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                id-prefix="sales-vat-book"
                hide-label
                @change="applyFilter"
            />
            <Button v-if="can('tax_reports.export')" as="a" :href="exportUrl" variant="secondary" tone="purple">
                <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                Export to Excel
            </Button>
            <Button v-if="can('tax_reports.export')" as="a" :href="pdfUrl" target="_blank" variant="secondary" tone="purple">
                <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                PDF
            </Button>
            <Button v-if="can('tax_reports.export')" as="a" :href="xmlUrl" variant="secondary" tone="purple">
                <FileCode class="h-[14px] w-[14px]" aria-hidden="true" />
                XML
            </Button>
        </PageHeader>

        <p class="mb-1 text-[12.5px] text-text-muted">Showing report for {{ rangeLabel }}</p>

        <p class="mb-4 text-[12.5px] text-text-muted">
            Includes capital sales. A cancelled invoice stays in the month it was issued and comes back out as
            a negative row in the month it was cancelled, so a filed month never changes.
        </p>

        <Card variant="panel" class="mb-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <Label class="mb-1">From date (BS)</Label>
                    <NepaliDateInput v-model="fromInput" />
                </div>
                <div>
                    <Label class="mb-1">To date (BS)</Label>
                    <NepaliDateInput v-model="toInput" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Store</Label>
                    <Select v-model="storeIdInput" :options="storeOptions" />
                </div>
                <Button variant="primary" tone="purple" :loading="isLoading" @click="applyFilter">Generate report</Button>
                <Button v-if="hasActiveFilter" variant="secondary" tone="purple" :disabled="isLoading" @click="resetFilters">Reset</Button>
            </div>
            <BranchReportNotes v-if="branchReport" :report="branchReport" hide-label />
        </Card>

        <Card variant="panel">
            <DataTable :columns="columns" :data="rows" :page-size="25" empty-message="No records for this period or filter. Try widening the date range." />

            <div class="mt-3 flex flex-wrap items-center justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div class="font-bold text-text-strong">Total</div>
                <div><span class="text-text-muted">Sub Total:</span> <span class="font-semibold">{{ formatMoney(totals.subtotal) }}</span></div>
                <div><span class="text-text-muted">Non-Taxable:</span> <span class="font-semibold">{{ formatMoney(totals.nontaxable_amount) }}</span></div>
                <div><span class="text-text-muted">Export Sales:</span> <span class="font-semibold">{{ formatMoney(totals.export_amount ?? '0.00') }}</span></div>
                <div><span class="text-text-muted">Discount:</span> <span class="font-semibold">{{ formatMoney(totals.discount ?? '0.00') }}</span></div>
                <div><span class="text-text-muted">Taxable amount:</span> <span class="font-semibold">{{ formatMoney(totals.taxable_amount) }}</span></div>
                <div><span class="text-text-muted">VAT:</span> <span class="font-semibold">{{ formatMoney(totals.vat_amount) }}</span></div>
                <div><span class="text-text-muted">Capital sales:</span> <span class="font-semibold">{{ formatMoney(totals.capital_amount) }}</span></div>
                <div><span class="text-text-muted">Round Off:</span> <span class="font-semibold">{{ formatMoney(totals.round_off ?? '0.00') }}</span></div>
                <div><span class="text-text-muted">Total amount:</span> <span class="font-bold text-primary">{{ formatMoney(totals.total) }}</span></div>
            </div>
        </Card>
    </div>
</template>
