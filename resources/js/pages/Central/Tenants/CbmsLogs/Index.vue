<script setup>
import { computed, h, onBeforeUnmount, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { Search, X } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Select from '@/components/ui/Select.vue';
import Input from '@/components/ui/Input.vue';
import Label from '@/components/ui/Label.vue';
import DataTable from '@/components/ui/DataTable.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import PaginatorNav from '@/components/ui/PaginatorNav.vue';
import CbmsStatusBadge from './components/CbmsStatusBadge.vue';
import {
    CBMS_DOCUMENT_TYPES,
    CBMS_STATUS_ORDER,
    displayAmount,
    displayText,
    documentTypeLabel,
    statusLabel,
} from './components/cbmsFormat';

defineOptions({ layout: AppLayout });

const props = defineProps({
    tenant: { type: Object, required: true },
    logs: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: null, to: null, prev_page_url: null, next_page_url: null }),
    },
    filters: { type: Object, default: () => ({ status: null, document_type: null, search: '' }) },
    counts: { type: Object, default: () => ({}) },
    cbmsEnabled: { type: Boolean, default: true },
    irdModeEnabled: { type: Boolean, default: true },
    statusOptions: { type: Array, default: () => [] },
    documentTypeOptions: { type: Array, default: () => [] },
});

const tenantName = computed(() => props.tenant.name ?? props.tenant.id);

useLayoutChrome(() => `CBMS logs - ${tenantName.value}`);

const basePath = computed(() => `/tenants/${props.tenant.id}/cbms-logs`);

const status = ref(props.filters.status ?? null);
const documentType = ref(props.filters.document_type ?? null);
const search = ref(props.filters.search ?? '');
const loading = ref(false);

const hasFilters = computed(() => !!(status.value || documentType.value || search.value.trim()));

function visit() {
    router.get(
        basePath.value,
        {
            status: status.value || undefined,
            document_type: documentType.value || undefined,
            search: search.value.trim() || undefined,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        },
    );
}

watch([status, documentType], visit);

let searchTimer = null;
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        if (search.value.trim() !== String(props.filters.search ?? '').trim()) {
            visit();
        }
    }, 400);
});
onBeforeUnmount(() => clearTimeout(searchTimer));

function clearFilters() {
    clearTimeout(searchTimer);
    status.value = null;
    documentType.value = null;
    search.value = '';
}

function toggleStatus(value) {
    status.value = status.value === value ? null : value;
}

// statusOptions normally arrives as [{value,label}]; tolerate a plain string list.
const statusSelectOptions = computed(() =>
    props.statusOptions.length > 0
        ? props.statusOptions.map((o) => (typeof o === 'string' ? { value: o, label: statusLabel(o) } : o))
        : CBMS_STATUS_ORDER.map((value) => ({ value, label: statusLabel(value) })),
);
const typeSelectOptions = Object.entries(CBMS_DOCUMENT_TYPES).map(([value, label]) => ({ value, label }));

const chips = computed(() =>
    CBMS_STATUS_ORDER.map((value) => ({
        value,
        label: statusLabel(value),
        count: Number(props.counts[value] ?? 0),
        alert: (value === 'needs_review' || value === 'failed') && Number(props.counts[value] ?? 0) > 0,
    })),
);

const showUrl = (row) => `${basePath.value}/${row.id}`;

const columns = [
    {
        id: 'document',
        header: 'Document',
        numeric: false,
        accessorFn: (row) => row.document_label ?? row.invoice_number ?? '',
        cell: ({ row }) =>
            h('div', { class: 'min-w-0' }, [
                h('div', { class: 'font-semibold text-text-strong' }, displayText(row.original.document_label ?? row.original.invoice_number)),
                h(
                    'div',
                    { class: 'text-xs text-text-muted' },
                    row.original.document_type === 'billreturn' && row.original.ref_invoice_number
                        ? `${documentTypeLabel(row.original.document_type)} against ${row.original.ref_invoice_number}`
                        : documentTypeLabel(row.original.document_type),
                ),
            ]),
    },
    { accessorKey: 'invoice_date_bs', header: 'Date (BS)', numeric: false, cell: ({ row }) => displayText(row.original.invoice_date_bs) },
    {
        id: 'buyer',
        header: 'Buyer',
        numeric: false,
        accessorFn: (row) => row.buyer_name ?? '',
        cell: ({ row }) =>
            h('div', { class: 'min-w-0' }, [
                h('div', {}, displayText(row.original.buyer_name)),
                row.original.buyer_pan ? h('div', { class: 'text-xs text-text-muted' }, `PAN ${row.original.buyer_pan}`) : null,
            ]),
    },
    {
        id: 'total_sales',
        header: 'Amount',
        numeric: true,
        accessorFn: (row) => row.total_sales,
        // Sorting a decimal string with the default sorter is lexical; the server already orders rows.
        enableSorting: false,
        cell: ({ row }) => displayAmount(row.original.total_sales),
    },
    {
        accessorKey: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) => h(CbmsStatusBadge, { status: row.original.status }),
    },
    { accessorKey: 'attempts', header: 'Attempts', numeric: true, cell: ({ row }) => String(row.original.attempts ?? 0) },
    { accessorKey: 'last_response_code', header: 'Last IRD code', numeric: false, cell: ({ row }) => displayText(row.original.last_response_code) },
    {
        accessorKey: 'error_message',
        header: 'Message',
        numeric: false,
        enableSorting: false,
        cell: ({ row }) =>
            h(
                'span',
                { class: 'block max-w-[220px] truncate text-text-muted', title: row.original.error_message ?? undefined },
                displayText(row.original.error_message),
            ),
    },
    {
        id: 'actions',
        header: '',
        numeric: false,
        enableSorting: false,
        cell: ({ row }) =>
            h(
                Link,
                {
                    href: showUrl(row.original),
                    class: 'text-sm font-semibold text-primary hover:underline',
                    'aria-label': `View CBMS log for ${row.original.document_label ?? row.original.invoice_number ?? row.original.id}`,
                },
                () => 'View',
            ),
    },
];
</script>

<template>
    <div>
        <PageHeader
            :title="`CBMS logs - ${tenantName}`"
            description="Each invoice and credit note this company reports to IRD (CBMS), with its sync status and IRD's last reply. Newest first."
            :back-href="`/tenants/${tenant.id}`"
            back-label="Back to company"
        />

        <div v-if="!cbmsEnabled" class="mb-5 border-[1.5px] border-warning-bg bg-warning-bg p-3 text-sm text-warning-text" role="status">
            CBMS reporting is switched off for this company. Existing logs are shown below, but nothing new is sent to IRD.
        </div>

        <div class="mb-5 flex flex-wrap gap-2" role="group" aria-label="Filter by status">
            <button
                v-for="chip in chips"
                :key="chip.value"
                type="button"
                :aria-pressed="status === chip.value"
                :class="[
                    'inline-flex cursor-pointer items-center gap-2 border-[1.5px] px-3 py-1.5 text-[13px] font-semibold transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-primary',
                    status === chip.value
                        ? 'border-primary bg-primary-tint text-primary'
                        : chip.alert
                          ? 'border-danger bg-danger-bg text-danger'
                          : 'border-border bg-bg-surface text-text-base hover:border-primary',
                ]"
                @click="toggleStatus(chip.value)"
            >
                {{ chip.label }}
                <span class="text-xs font-bold">{{ chip.count }}</span>
            </button>
        </div>

        <Card variant="panel" class="bg-bg-surface p-0">
            <div class="flex flex-col gap-3 border-b border-border p-4 lg:flex-row lg:items-end">
                <div class="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="min-w-0">
                        <Label for="cbms-filter-status" class="mb-1.5">Status</Label>
                        <Select id="cbms-filter-status" v-model="status" :options="statusSelectOptions" placeholder="All statuses" />
                    </div>
                    <div class="min-w-0">
                        <Label for="cbms-filter-type" class="mb-1.5">Document type</Label>
                        <Select id="cbms-filter-type" v-model="documentType" :options="typeSelectOptions" placeholder="All types" />
                    </div>
                    <div class="min-w-0">
                        <Label for="cbms-filter-search" class="mb-1.5">Search</Label>
                        <Input id="cbms-filter-search" v-model="search" :icon="Search" type="search" placeholder="Invoice no., buyer or PAN" autocomplete="off" />
                    </div>
                </div>
                <Button v-if="hasFilters" variant="secondary" tone="neutral" @click="clearFilters">
                    <X class="size-4" aria-hidden="true" />
                    Clear
                </Button>
            </div>

            <div class="p-4" :aria-busy="loading">
                <p v-if="logs.data.length > 0" class="mb-3 text-xs text-text-muted" aria-live="polite">Showing {{ logs.from }}–{{ logs.to }} of {{ logs.total }}</p>

                <DataTable
                    :columns="columns"
                    :data="logs.data"
                    :page-size="Math.max(logs.data.length, 1)"
                    hide-pagination
                    :empty-message="hasFilters ? 'No CBMS logs match these filters. Try clearing them.' : 'No CBMS logs yet. Invoices and credit notes appear here once they are queued for IRD.'"
                />

                <PaginatorNav :paginator="logs" label="CBMS log pagination" />
            </div>
        </Card>
    </div>
</template>
