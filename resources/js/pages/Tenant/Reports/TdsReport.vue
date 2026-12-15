<script setup>
import { computed, h, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Button from '@/components/ui/Button.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Label from '@/components/ui/Label.vue';
import { FileSpreadsheet, FileText } from '@lucide/vue';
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
    sales: { type: Array, default: () => [] },
    purchases: { type: Array, default: () => [] },
    salesTotal: { type: String, default: '0.00' },
    purchasesTotal: { type: String, default: '0.00' },
    // Never netted: TDS deducted by us is deposited in full; TDS deducted
    // from us is an advance income-tax credit claimed separately.
    tdsPayable: { type: String, default: '0.00' },
    tdsReceivable: { type: String, default: '0.00' },
    stores: { type: Array, default: () => [] },
    from: { type: String, required: true },
    to: { type: String, required: true },
    storeId: { type: [Number, null], default: null },
    // Branch filter; null when the company has no branches. Rows then carry `branch`.
    branchReport: { type: [Object, null], default: null },
});

useLayoutChrome('TDS Report');

const from = ref(props.from);
const to = ref(props.to);
const storeId = ref(props.storeId);
const branchFilter = useBranchReportFilter(() => props.branchReport);
const { label: branchWord } = useBranchLabel();

const storeOptions = computed(() => [
    { value: null, label: 'All stores' },
    ...props.stores.map((store) => ({ value: store.id, label: store.name })),
]);

const rangeLabel = computed(
    () => `BS ${formatBsDate(props.from)} to ${formatBsDate(props.to)} (AD ${props.from} to ${props.to})`,
);

function applyFilter() {
    router.get(
        window.location.pathname,
        { from: from.value, to: to.value, store_id: storeId.value ?? undefined, ...branchFilter.toQuery() },
        { preserveState: true, preserveScroll: true },
    );
}

// Built from the applied props (what the server rendered), never the unsaved
// inputs, so the file always matches the tables on screen.
function fileUrl(suffix) {
    const params = new URLSearchParams({ from: props.from, to: props.to });
    if (props.storeId) {
        params.set('store_id', String(props.storeId));
    }
    branchFilter.appendTo(params);

    return `/reports/tds/${suffix}?${params.toString()}`;
}

const exportUrl = computed(() => fileUrl('export'));
const pdfUrl = computed(() => fileUrl('pdf'));

const entryLabels = {
    invoice: 'Invoice',
    credit_note: 'Credit note',
    debit_note: 'Debit note',
    cancelled: 'Cancelled',
    credit_note_cancelled: 'Credit note cancelled',
    debit_note_cancelled: 'Debit note cancelled',
};

function entryCell({ row }) {
    const label = entryLabels[row.original.entry] ?? row.original.entry;

    return row.original.entry === 'invoice'
        ? label
        : h('span', { class: 'text-danger font-semibold' }, label);
}

function columnsFor(partyHeader, documentHeader) {
    const branchColumn = props.branchReport
        ? [{ id: 'branch', header: branchWord(), numeric: false, cell: ({ row }) => row.original.branch ?? '-' }]
        : [];

    return [
        { id: 'date_bs', header: 'Date (BS)', numeric: false, cell: ({ row }) => formatBsDate(row.original.date) },
        { accessorKey: 'date', header: 'Date (AD)' },
        {
            id: 'document_number',
            header: documentHeader,
            numeric: false,
            cell: ({ row }) => row.original.document_number ?? '-',
        },
        { id: 'party', header: partyHeader, numeric: false, cell: ({ row }) => row.original.party ?? '-' },
        ...branchColumn,
        { id: 'entry', header: 'Entry', numeric: false, cell: entryCell },
        { id: 'base_total', header: 'Gross Total', numeric: true, cell: ({ row }) => formatMoney(row.original.base_total) },
        {
            id: 'tds_rate',
            header: 'TDS Rate',
            numeric: true,
            // Sales carry no stored TDS rate: the amount is typed directly,
            // never derived from a rate x base calculation, so there is
            // nothing to show for a sale row.
            cell: ({ row }) => (row.original.tds_rate != null ? `${row.original.tds_rate}%` : '-'),
        },
        { id: 'tds_amount', header: 'TDS Amount', numeric: true, cell: ({ row }) => formatMoney(row.original.tds_amount) },
        { id: 'tds_account', header: 'TDS Account', numeric: false, cell: ({ row }) => row.original.tds_account ?? '-' },
    ];
}

const salesColumns = computed(() => columnsFor('Customer', 'Invoice #'));
const purchaseColumns = computed(() => columnsFor('Supplier', 'Bill #'));
</script>

<template>
    <div>
        <PageHeader
            title="TDS Report"
            description="Tax deducted at source on sales (credit you can claim) and purchases (amount you must pay to the tax office)."
        >
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                id-prefix="tds-report"
                hide-label
                @change="applyFilter"
            />
            <template v-if="can('tax_reports.export')">
                <Button as="a" :href="exportUrl" variant="secondary" tone="purple">
                    <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                    Export to Excel
                </Button>
                <Button as="a" :href="pdfUrl" target="_blank" rel="noopener" variant="secondary" tone="purple">
                    <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                    Export to PDF
                </Button>
            </template>
        </PageHeader>

        <p class="mb-4 text-[12.5px] text-text-muted">
            One row per event, in the period the event happened. A credit or debit note reverses TDS in its
            own period using the exact amount its voucher posted, and a cancellation reverses in the period
            it was cancelled, so an already-filed month never changes.
        </p>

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
                    <Label class="mb-1">Store</Label>
                    <Select v-model="storeId" :options="storeOptions" />
                </div>
                <Button variant="primary" tone="purple" @click="applyFilter">Generate report</Button>
            </div>
            <p class="mt-2 text-[12px] text-text-muted">Showing report for {{ rangeLabel }}</p>
            <BranchReportNotes v-if="branchReport" :report="branchReport" hide-label />
        </Card>

        <Card variant="panel" title="TDS on Sales (claimable credit)" class="mb-4">
            <DataTable :columns="salesColumns" :data="sales" :page-size="25" empty-message="No transactions in this period. Try widening the date range." />

            <div class="mt-3 flex flex-wrap justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div><span class="text-text-muted">Total TDS on Sales:</span> <span class="font-semibold">{{ formatMoney(salesTotal) }}</span></div>
            </div>
        </Card>

        <Card variant="panel" title="TDS on Purchases (liability to remit)" class="mb-4">
            <DataTable :columns="purchaseColumns" :data="purchases" :page-size="25" empty-message="No transactions in this period. Try widening the date range." />

            <div class="mt-3 flex flex-wrap justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div><span class="text-text-muted">Total TDS on Purchases:</span> <span class="font-semibold">{{ formatMoney(purchasesTotal) }}</span></div>
            </div>
        </Card>

        <Card variant="panel">
            <div class="flex items-center px-1 py-1 text-[14px] font-bold text-text-strong">
                <div class="flex-1">TDS payable (deducted by us, to deposit)</div>
                <div class="w-32 text-right">{{ formatMoney(tdsPayable) }}</div>
            </div>
            <div class="flex items-center px-1 py-1 text-[14px] font-bold text-text-strong">
                <div class="flex-1">TDS receivable (deducted from us, advance tax credit)</div>
                <div class="w-32 text-right">{{ formatMoney(tdsReceivable) }}</div>
            </div>
            <p class="mt-2 px-1 text-[12px] text-text-muted">
                These are not netted: TDS deducted by you must be deposited in full, and TDS deducted from you is
                claimed against your income tax.
            </p>
        </Card>
    </div>
</template>
