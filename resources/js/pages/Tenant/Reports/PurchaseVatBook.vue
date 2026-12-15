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
            vat_amount: '0.00',
            capital_amount: '0.00',
            fixed_asset_vat_amount: '0.00',
            tds_amount: '0.00',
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

useLayoutChrome('Purchase VAT Book');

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

    return `/reports/purchase-vat-book/export?${params.toString()}`;
});
const pdfUrl = computed(() => exportUrl.value.replace('/export?', '/pdf?'));
const xmlUrl = computed(() => exportUrl.value.replace('/export?', '/xml?'));

const baseColumns = [
    { accessorKey: 'sn', header: 'SN', numeric: true },
    { id: 'date_bs', header: 'Date (BS)', numeric: false, cell: ({ row }) => formatBsDate(row.original.date) },
    { accessorKey: 'date', header: 'Date (AD)' },
    // The supplier's own bill number: an input-VAT claim is checked against
    // the seller's invoice, not against our internal voucher number.
    { id: 'bill_number', header: 'Bill #', numeric: false, cell: ({ row }) => row.original.bill_number ?? '-' },
    { id: 'supplier', header: 'Supplier', numeric: false, cell: ({ row }) => row.original.supplier ?? '-' },
    { id: 'supplier_pan', header: 'Supplier PAN', numeric: false, cell: ({ row }) => row.original.supplier_pan ?? '-' },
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
    { id: 'taxable_amount', header: 'Taxable amount', numeric: true, cell: ({ row }) => formatMoney(row.original.taxable_amount) },
    { id: 'vat_amount', header: 'VAT', numeric: true, cell: ({ row }) => formatMoney(row.original.vat_amount) },
    { id: 'capital_amount', header: 'Capital purchase amount', numeric: true, cell: ({ row }) => formatMoney(row.original.capital_amount) },
    {
        id: 'fixed_asset_vat_amount',
        header: 'Fixed-asset VAT (of which)',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.fixed_asset_vat_amount),
    },
    { id: 'round_off', header: 'Round Off', numeric: true, cell: ({ row }) => formatMoney(row.original.round_off ?? '0.00') },
    { id: 'total', header: 'Total amount', numeric: true, cell: ({ row }) => formatMoney(row.original.total) },
    // Withheld from the supplier and paid to the IRD; part of the total, not extra to it.
    { id: 'tds_amount', header: 'TDS withheld', numeric: true, cell: ({ row }) => formatMoney(row.original.tds_amount ?? '0.00') },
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
    const at = baseColumns.findIndex((column) => column.id === 'bill_number') + 1;

    return [...baseColumns.slice(0, at), branchColumn, ...baseColumns.slice(at)];
});
</script>

<template>
    <div>
        <PageHeader title="Purchase VAT Book" description="Purchase VAT Book: VAT paid on each purchase, formatted for the VAT return.">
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
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                id-prefix="purchase-vat-book"
                hide-label
                @change="applyFilter"
            />
        </PageHeader>

        <p class="mb-1 text-[12.5px] text-text-muted">Showing report for {{ rangeLabel }}</p>

        <p class="mb-4 text-[12.5px] text-text-muted">
            Includes capital purchases in their own column. A cancelled bill stays in the month it was
            received and comes back out as a negative row in the month it was cancelled.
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
                <div><span class="text-text-muted">Taxable amount:</span> <span class="font-semibold">{{ formatMoney(totals.taxable_amount) }}</span></div>
                <div><span class="text-text-muted">VAT:</span> <span class="font-semibold">{{ formatMoney(totals.vat_amount) }}</span></div>
                <div><span class="text-text-muted">Capital purchases:</span> <span class="font-semibold">{{ formatMoney(totals.capital_amount) }}</span></div>
                <div><span class="text-text-muted">Fixed-asset VAT (of which):</span> <span class="font-semibold">{{ formatMoney(totals.fixed_asset_vat_amount) }}</span></div>
                <div><span class="text-text-muted">Round Off:</span> <span class="font-semibold">{{ formatMoney(totals.round_off ?? '0.00') }}</span></div>
                <div><span class="text-text-muted">Total amount:</span> <span class="font-bold">{{ formatMoney(totals.total) }}</span></div>
                <div><span class="text-text-muted">TDS withheld:</span> <span class="font-semibold">{{ formatMoney(totals.tds_amount ?? '0.00') }}</span></div>
            </div>
        </Card>
    </div>
</template>
