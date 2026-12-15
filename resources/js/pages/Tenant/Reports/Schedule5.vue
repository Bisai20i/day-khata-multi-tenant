<script setup>
import { computed, h, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Input from '@/components/ui/Input.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Label from '@/components/ui/Label.vue';
import { FileCode, FileSpreadsheet, FileText } from '@lucide/vue';
import { formatMoney } from '@/lib/money';
import { usePermissions } from '@/composables/usePermissions';

defineOptions({ layout: AppLayout });

const { can } = usePermissions();

const emptyTotals = () => ({
    count: 0,
    amount: '0.00',
    discount: '0.00',
    taxable_amount: '0.00',
    non_taxable_amount: '0.00',
    export_amount: '0.00',
    tax_amount: '0.00',
    total_amount: '0.00',
    vat_refund_amount: '0.00',
});

const props = defineProps({
    report: {
        type: Object,
        default: () => ({
            rows: [],
            totals: { invoices: emptyTotals(), credit_notes: emptyTotals(), inactive_count: 0 },
            filters: {},
        }),
    },
    filters: { type: Object, default: () => ({}) },
    fiscalYears: { type: Array, default: () => [] },
    documentTypeOptions: {
        type: Array,
        default: () => [
            { value: 'invoice', label: 'Invoice' },
            { value: 'credit_note', label: 'Credit Note' },
        ],
    },
});

useLayoutChrome('IRD Schedule 5');

const rows = computed(() => props.report?.rows ?? []);
const invoiceTotals = computed(() => ({ ...emptyTotals(), ...(props.report?.totals?.invoices ?? {}) }));
const creditNoteTotals = computed(() => ({ ...emptyTotals(), ...(props.report?.totals?.credit_notes ?? {}) }));
const inactiveCount = computed(() => props.report?.totals?.inactive_count ?? 0);

// Unsaved filter inputs; they follow the applied props after every visit.
const fromInput = ref(props.filters?.from ?? '');
const toInput = ref(props.filters?.to ?? '');
const fiscalYearInput = ref(props.filters?.fiscal_year_id ?? null);
const documentTypeInput = ref(props.filters?.document_type ?? null);
const statusInput = ref(props.filters?.status ?? null);
const syncInput = ref(props.filters?.sync ?? null);
const searchInput = ref(props.filters?.search ?? '');

watch(
    () => props.filters,
    (filters) => {
        fromInput.value = filters?.from ?? '';
        toInput.value = filters?.to ?? '';
        fiscalYearInput.value = filters?.fiscal_year_id ?? null;
        documentTypeInput.value = filters?.document_type ?? null;
        statusInput.value = filters?.status ?? null;
        syncInput.value = filters?.sync ?? null;
        searchInput.value = filters?.search ?? '';
    },
    { deep: true },
);

const fiscalYearOptions = computed(() => [
    { value: null, label: 'All fiscal years' },
    ...props.fiscalYears.map((fiscalYear) => ({ value: fiscalYear.id, label: fiscalYear.name })),
]);

const documentTypeSelectOptions = computed(() => [{ value: null, label: 'All documents' }, ...props.documentTypeOptions]);

const statusOptions = [
    { value: null, label: 'All' },
    { value: 'active', label: 'Active' },
    { value: 'inactive', label: 'Inactive' },
];

const syncOptions = [
    { value: null, label: 'All' },
    { value: 'synced', label: 'Synced' },
    { value: 'unsynced', label: 'Not synced' },
];

const isLoading = ref(false);

/**
 * Query-string object from a filter source, leaving out every empty value.
 */
function queryFrom({ from, to, fiscalYearId, documentType, status, sync, search }) {
    const query = {};
    const entries = {
        from,
        to,
        fiscal_year_id: fiscalYearId,
        document_type: documentType,
        status,
        sync,
        search: typeof search === 'string' ? search.trim() : search,
    };

    for (const [key, value] of Object.entries(entries)) {
        if (value !== null && value !== undefined && value !== '') {
            query[key] = value;
        }
    }

    return query;
}

// The server always fills in a default date range, so dates alone never count
// as an active filter.
const hasActiveFilter = computed(
    () =>
        Object.keys(
            queryFrom({
                fiscalYearId: fiscalYearInput.value,
                documentType: documentTypeInput.value,
                status: statusInput.value,
                sync: syncInput.value,
                search: searchInput.value,
            }),
        ).length > 0 ||
        Object.keys(
            queryFrom({
                fiscalYearId: props.filters?.fiscal_year_id,
                documentType: props.filters?.document_type,
                status: props.filters?.status,
                sync: props.filters?.sync,
                search: props.filters?.search,
            }),
        ).length > 0,
);

// Picking a fiscal year means "that year's own range": drop the pre-filled
// dates so they are not intersected with the year.
function onFiscalYearChange(value) {
    fiscalYearInput.value = value;
    fromInput.value = '';
    toInput.value = '';
}

function applyFilter() {
    // The server needs both dates or neither.
    const hasBothDates = Boolean(fromInput.value) && Boolean(toInput.value);

    router.get(
        window.location.pathname,
        queryFrom({
            from: hasBothDates ? fromInput.value : null,
            to: hasBothDates ? toInput.value : null,
            fiscalYearId: fiscalYearInput.value,
            documentType: documentTypeInput.value,
            status: statusInput.value,
            sync: syncInput.value,
            search: searchInput.value,
        }),
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (isLoading.value = true),
            onFinish: () => (isLoading.value = false),
        },
    );
}

function resetFilters() {
    fromInput.value = '';
    toInput.value = '';
    fiscalYearInput.value = null;
    documentTypeInput.value = null;
    statusInput.value = null;
    syncInput.value = null;
    searchInput.value = '';
    applyFilter();
}

// Built from the applied props (what the server rendered), never the unsaved
// inputs, so each file always matches the table on screen.
function exportUrl(format) {
    const params = new URLSearchParams(
        queryFrom({
            from: props.filters?.from,
            to: props.filters?.to,
            fiscalYearId: props.filters?.fiscal_year_id,
            documentType: props.filters?.document_type,
            status: props.filters?.status,
            sync: props.filters?.sync,
            search: props.filters?.search,
        }),
    );
    const query = params.toString();

    return `/reports/schedule-5/${format}${query ? `?${query}` : ''}`;
}

const excelUrl = computed(() => exportUrl('export'));
const pdfUrl = computed(() => exportUrl('pdf'));
const xmlUrl = computed(() => exportUrl('xml'));

// Money cells arrive as decimal strings; a missing value shows a dash.
function money(value) {
    return value === null || value === undefined || value === '' ? '-' : formatMoney(value);
}

function text(value) {
    return value === null || value === undefined || value === '' ? '-' : String(value);
}

function isCreditNote(row) {
    return row.document_type === 'credit_note';
}

// Inactive bills are muted; credit notes are tinted so they stand apart from invoices.
function cellClass(row) {
    if (row.is_bill_active === false) {
        return 'text-text-faint';
    }

    return isCreditNote(row) ? 'text-danger' : '';
}

function styled(row, content, extraClass = '') {
    return h('span', { class: [cellClass(row), extraClass] }, content);
}

function yesNoBadge(value, { yes = 'success', no = 'neutral', title } = {}) {
    return h(Badge, { variant: value ? yes : no, pill: true, title }, () => (value ? 'Yes' : 'No'));
}

const columns = [
    { id: 'fiscal_year_bs', header: 'Fiscal Year', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.fiscal_year_bs)) },
    {
        id: 'document_type',
        header: 'Doc Type',
        numeric: false,
        cell: ({ row }) =>
            h(
                Badge,
                { variant: isCreditNote(row.original) ? 'warning' : 'info', pill: true },
                () => (isCreditNote(row.original) ? 'Credit Note' : 'Invoice'),
            ),
    },
    {
        id: 'bill_no',
        header: 'Bill No',
        numeric: false,
        cell: ({ row }) => {
            const bill = row.original;
            const children = [styled(bill, text(bill.bill_no), 'font-semibold')];

            if (bill.is_bill_active === false) {
                const reasons = [bill.inactive_reason, bill.cancel_reason].filter((reason) => reason);

                children.push(
                    h('div', { class: 'mt-1 flex flex-wrap items-center gap-1' }, [
                        h(Badge, { variant: 'danger', pill: true, title: reasons.join(' / ') || undefined }, () => 'Inactive'),
                        reasons.length > 0 ? h('span', { class: 'text-[11px] text-text-muted' }, reasons.join(' / ')) : null,
                    ]),
                );
            }

            return h('div', {}, children);
        },
    },
    { id: 'ref_bill_no', header: 'Ref Bill No', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.ref_bill_no)) },
    { id: 'customer_name', header: 'Customer', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.customer_name)) },
    { id: 'customer_pan', header: 'PAN', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.customer_pan)) },
    { id: 'bill_date_bs', header: 'Bill Date (BS)', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.bill_date_bs)) },
    { id: 'amount', header: 'Amount', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.amount)) },
    { id: 'discount', header: 'Discount', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.discount)) },
    { id: 'non_taxable_amount', header: 'Non-Taxable', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.non_taxable_amount)) },
    { id: 'export_amount', header: 'Export', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.export_amount)) },
    { id: 'taxable_amount', header: 'Taxable', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.taxable_amount)) },
    { id: 'tax_amount', header: 'Tax', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.tax_amount)) },
    { id: 'total_amount', header: 'Total', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.total_amount), 'font-semibold') },
    { id: 'vat_refund_amount', header: 'VAT Refund', numeric: true, cell: ({ row }) => styled(row.original, money(row.original.vat_refund_amount)) },
    {
        id: 'sync_with_ird',
        header: 'Synced',
        numeric: false,
        cell: ({ row }) => yesNoBadge(row.original.sync_with_ird === true, { no: 'warning', title: row.original.synced_at ?? undefined }),
    },
    {
        id: 'is_bill_printed',
        header: 'Printed',
        numeric: false,
        cell: ({ row }) =>
            yesNoBadge(row.original.is_bill_printed === true, {
                title: row.original.print_count ? `Printed ${row.original.print_count} time(s)` : undefined,
            }),
    },
    {
        id: 'is_bill_active',
        header: 'Active',
        numeric: false,
        cell: ({ row }) => yesNoBadge(row.original.is_bill_active !== false, { no: 'danger' }),
    },
    { id: 'printed_time', header: 'Printed Time', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.printed_time)) },
    {
        id: 'entered_by_name',
        header: 'Entered By',
        numeric: false,
        cell: ({ row }) => h('span', { class: cellClass(row.original), title: row.original.entered_at ?? undefined }, text(row.original.entered_by_name)),
    },
    { id: 'printed_by_name', header: 'Printed By', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.printed_by_name)) },
    { id: 'is_realtime', header: 'Realtime', numeric: false, cell: ({ row }) => yesNoBadge(row.original.is_realtime === true) },
    { id: 'payment_method', header: 'Payment Method', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.payment_method)) },
    { id: 'transaction_id', header: 'Transaction ID', numeric: false, cell: ({ row }) => styled(row.original, text(row.original.transaction_id)) },
];

const totalFields = [
    { key: 'amount', label: 'Amount' },
    { key: 'discount', label: 'Discount' },
    { key: 'non_taxable_amount', label: 'Non-Taxable' },
    { key: 'export_amount', label: 'Export' },
    { key: 'taxable_amount', label: 'Taxable' },
    { key: 'tax_amount', label: 'Tax' },
    { key: 'vat_refund_amount', label: 'VAT Refund' },
    { key: 'total_amount', label: 'Total', strong: true },
];

const totalBlocks = computed(() => [
    { id: 'invoices', title: 'Invoices', totals: invoiceTotals.value },
    { id: 'credit_notes', title: 'Credit Notes', totals: creditNoteTotals.value },
]);
</script>

<template>
    <div>
        <PageHeader title="IRD Schedule 5" description="Schedule 5 bill register: every invoice and credit note with its IRD sync, print and active state.">
            <template v-if="can('tax_reports.export')">
                <Button as="a" :href="excelUrl" variant="secondary" tone="purple">
                    <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                    Export to Excel
                </Button>
                <Button as="a" :href="pdfUrl" variant="secondary" tone="purple">
                    <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                    PDF
                </Button>
                <Button as="a" :href="xmlUrl" variant="secondary" tone="purple">
                    <FileCode class="h-[14px] w-[14px]" aria-hidden="true" />
                    XML
                </Button>
            </template>
        </PageHeader>

        <p class="mb-4 text-[12.5px] text-text-muted">
            Inactive bills are listed but excluded from the totals.
            <span v-if="inactiveCount > 0" class="font-semibold text-text-base">
                {{ inactiveCount }} inactive {{ inactiveCount === 1 ? 'bill is' : 'bills are' }} listed in this report.
            </span>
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
                <div class="w-44">
                    <Label class="mb-1">Fiscal year</Label>
                    <Select :model-value="fiscalYearInput" :options="fiscalYearOptions" @update:model-value="onFiscalYearChange" />
                </div>
                <div class="w-44">
                    <Label class="mb-1">Document type</Label>
                    <Select v-model="documentTypeInput" :options="documentTypeSelectOptions" />
                </div>
                <div class="w-36">
                    <Label class="mb-1">Status</Label>
                    <Select v-model="statusInput" :options="statusOptions" />
                </div>
                <div class="w-36">
                    <Label class="mb-1">IRD sync</Label>
                    <Select v-model="syncInput" :options="syncOptions" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Search</Label>
                    <Input v-model="searchInput" placeholder="Bill no, customer or PAN" @keydown.enter="applyFilter" />
                </div>
                <Button variant="primary" tone="purple" :loading="isLoading" @click="applyFilter">Generate report</Button>
                <Button v-if="hasActiveFilter" variant="secondary" tone="purple" :disabled="isLoading" @click="resetFilters">Reset</Button>
            </div>
        </Card>

        <div class="mb-4 grid gap-4 md:grid-cols-2">
            <Card v-for="block in totalBlocks" :key="block.id" variant="panel">
                <div class="mb-2 flex items-center justify-between">
                    <h3 class="text-[13px] font-bold text-text-strong">{{ block.title }} (active only)</h3>
                    <Badge :variant="block.id === 'credit_notes' ? 'warning' : 'info'" pill>{{ block.totals.count }} bills</Badge>
                </div>
                <dl class="grid grid-cols-2 gap-x-6 gap-y-1 text-[12.5px]">
                    <div v-for="field in totalFields" :key="field.key" class="flex items-center justify-between gap-3">
                        <dt class="text-text-muted">{{ field.label }}</dt>
                        <dd :class="field.strong ? 'font-bold text-primary' : 'font-semibold'" class="[font-variant-numeric:tabular-nums]">
                            {{ money(block.totals[field.key]) }}
                        </dd>
                    </div>
                </dl>
            </Card>
        </div>

        <Card variant="panel">
            <DataTable :columns="columns" :data="rows" :page-size="25" empty-message="No bills match this period or filter. Try widening the date range." />
        </Card>
    </div>
</template>
