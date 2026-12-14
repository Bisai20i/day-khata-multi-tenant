<script setup>
import { computed, h, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import DataTable from '@/components/ui/DataTable.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Label from '@/components/ui/Label.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';
import { formatBsDate } from '@/lib/format.js';
import { formatMoney } from '@/lib/money.js';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchLabel } from '@/composables/useBranchLabel';

defineOptions({ layout: AppLayout });

const { can } = usePermissions();
const { label: branchLabel } = useBranchLabel();

const props = defineProps({
    rows: { type: Array, default: () => [] },
    from: { type: String, default: null },
    to: { type: String, default: null },
    kind: { type: String, default: null },
});

useLayoutChrome('Corrected / Credit-Noted Invoices');

const from = ref(props.from ?? '');
const to = ref(props.to ?? '');
const kind = ref(props.kind);

const kindOptions = [
    { value: null, label: 'All' },
    { value: 'correction', label: 'Correction' },
    { value: 'cancellation', label: 'Cancellation' },
];

const isLoading = ref(false);

const hasActiveFilter = computed(() => from.value !== '' || to.value !== '' || kind.value !== null);

function resetFilters() {
    from.value = '';
    to.value = '';
    kind.value = null;
    applyFilter();
}

function applyFilter() {
    router.get(
        window.location.pathname,
        {
            from: from.value || undefined,
            to: to.value || undefined,
            kind: kind.value ?? undefined,
        },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (isLoading.value = true),
            onFinish: () => (isLoading.value = false),
        },
    );
}

// Print / Export carry the filters the server applied to the rows on screen.
const filterQuery = computed(() => {
    const query = new URLSearchParams();
    if (props.from) {
        query.set('from', props.from);
    }
    if (props.to) {
        query.set('to', props.to);
    }
    if (props.kind) {
        query.set('kind', props.kind);
    }
    const text = query.toString();

    return text === '' ? '' : `?${text}`;
});

const hasBranch = computed(() => props.rows.some((row) => row.branch));

function bsDate(value) {
    return value ? formatBsDate(value.slice(0, 10)) || value : '-';
}

function money(value) {
    return value === null || value === undefined || value === '' ? '-' : formatMoney(value);
}

function stacked(primary, secondary) {
    return h('div', [
        h('div', primary),
        secondary ? h('div', { class: 'text-xs text-text-muted' }, secondary) : null,
    ]);
}

const columns = computed(() => [
    { accessorKey: 'original_invoice', header: 'Original invoice' },
    { id: 'original_date', header: 'Date (BS)', numeric: false, cell: ({ row }) => bsDate(row.original.original_date) },
    { accessorKey: 'buyer', header: 'Buyer', cell: ({ row }) => row.original.buyer ?? '-' },
    { id: 'original_total', header: 'Total', numeric: true, cell: ({ row }) => money(row.original.original_total) },
    {
        id: 'kind',
        header: 'Kind',
        numeric: false,
        cell: ({ row }) =>
            row.original.kind === 'correction'
                ? h(Badge, { variant: 'warning', pill: true }, () => 'Corrected')
                : h(Badge, { variant: 'danger', pill: true }, () => 'Cancelled'),
    },
    {
        id: 'credit_note',
        header: 'Credit note',
        numeric: false,
        cell: ({ row }) =>
            stacked(
                row.original.credit_note_number ?? '-',
                row.original.credit_note_date ? bsDate(row.original.credit_note_date) : null,
            ),
    },
    { accessorKey: 'reason', header: 'Reason', cell: ({ row }) => row.original.reason ?? '-' },
    {
        id: 'done_by',
        header: 'Done by',
        numeric: false,
        cell: ({ row }) => stacked(row.original.done_by ?? '-', row.original.done_at ? bsDate(row.original.done_at) : null),
    },
    {
        id: 'replacement',
        header: 'Replaced by',
        numeric: false,
        cell: ({ row }) =>
            row.original.replacement_invoice
                ? stacked(row.original.replacement_invoice, row.original.replacement_date ? bsDate(row.original.replacement_date) : null)
                : '-',
    },
    ...(hasBranch.value
        ? [
              {
                  id: 'branch',
                  header: branchLabel(),
                  numeric: false,
                  cell: ({ row }) => (row.original.branch ? h(BranchBadge, { branch: row.original.branch }) : '-'),
              },
          ]
        : []),
]);
</script>

<template>
    <div>
        <PageHeader
            title="Corrected / Credit-Noted Invoices"
            description="Invoices that were corrected or cancelled by credit note. The original invoice stays on record; it is offset by the credit note and, for a correction, replaced by a new invoice."
        >
            <template v-if="can('cancelled_documents.export')">
                <a :href="`/reports/corrected-invoices/print${filterQuery}`" target="_blank" rel="noopener"><Button variant="secondary" tone="purple">Print</Button></a>
                <a :href="`/reports/corrected-invoices/export${filterQuery}`"><Button variant="secondary" tone="purple">Export</Button></a>
            </template>
        </PageHeader>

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
                    <Label class="mb-1">Kind</Label>
                    <Select v-model="kind" :options="kindOptions" />
                </div>
                <Button variant="primary" tone="purple" :loading="isLoading" @click="applyFilter">Generate report</Button>
                <Button v-if="hasActiveFilter" variant="secondary" tone="purple" :disabled="isLoading" @click="resetFilters">Reset</Button>
            </div>
        </Card>

        <Card variant="panel">
            <DataTable :columns="columns" :data="rows" :page-size="25" empty-message="No corrected or credit-noted invoices for this period or filter." />
        </Card>
    </div>
</template>
