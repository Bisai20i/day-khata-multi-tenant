<script setup>
import { h, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Ban, Printer, Search, Upload } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import OpeningStockImportModal from '@/components/inventory/OpeningStockImportModal.vue';
import { useToast } from '@/composables/useToast';
import { usePermissions } from '@/composables/usePermissions';
import { formatMoney, formatQuantity } from '@/lib/money.js';
import { formatBsDate } from '@/lib/format.js';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear } = useOpenFiscalYear();
const { can } = usePermissions();
const { branchColumns } = useBranchListColumn();

const props = defineProps({
    openingBatches: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({ from: null, to: null }) },
    hasOpeningStockImport: { type: Boolean, default: false },
});

const page = usePage();
const { toast } = useToast();
useLayoutChrome('Opening Stock');

// The import redirects back to this same route + component, so watch the
// flash prop rather than relying on a re-mount.
watch(
    () => page.props.flash?.status,
    (status) => {
        if (status) toast({ message: status, variant: 'success' });
    },
    { immediate: true },
);

const importModal = ref(null);

const dateFilter = ref({ from: props.filters.from ?? '', to: props.filters.to ?? '' });
watch(
    () => props.filters,
    (filters) => {
        dateFilter.value = { from: filters.from ?? '', to: filters.to ?? '' };
    },
);

const filtering = ref(false);
function applyDateFilter() {
    router.get('/opening-stock', { from: dateFilter.value.from, to: dateFilter.value.to }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => (filtering.value = true),
        onFinish: () => (filtering.value = false),
    });
}

const cancelling = ref(null);
const cancelForm = useForm({ reason: '' });

function openCancel(batch) {
    cancelling.value = batch;
    cancelForm.reset();
    cancelForm.clearErrors();
}

function onCancelOpenChange(value) {
    if (!value) cancelling.value = null;
}

function submitCancel() {
    cancelForm.post(`/stock-adjustments/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
        },
    });
}

function linesSummary(batch) {
    if (!batch.lines?.length) return '-';
    return batch.lines
        .map((line) => `${line.item?.name ?? '-'} (${formatQuantity(line.quantity)} ${line.item_unit?.name ?? line.item?.unit ?? ''})`)
        .join(', ');
}

const columns = [
    {
        id: 'date',
        header: 'Date (BS)',
        numeric: false,
        cell: ({ row }) =>
            h('div', { class: 'whitespace-nowrap' }, [
                formatBsDate(row.original.date),
                h('span', { class: 'ml-1 text-text-faint' }, `(${String(row.original.date ?? '').slice(0, 10)})`),
            ]),
    },
    ...branchColumns(),
    { id: 'lines', header: 'Items', numeric: false, cell: ({ row }) => linesSummary(row.original) },
    { id: 'total_value', header: 'Total value', numeric: true, cell: ({ row }) => formatMoney(row.original.total_value) },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(
                'span',
                { class: row.original.status === 'cancelled' ? 'text-danger font-semibold' : 'text-success font-semibold' },
                row.original.status === 'cancelled' ? 'Cancelled' : 'Posted',
            ),
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            h('div', { class: 'flex items-center gap-1' }, [
                can('stock_adjustments.print')
                    ? h(Tooltip, { label: 'Print' }, () =>
                        h(
                            'a',
                            {
                                href: `/stock-adjustments/${row.original.id}/print`,
                                target: '_blank',
                                rel: 'noopener',
                                class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                'aria-label': 'Print opening stock',
                            },
                            [h(Printer, { class: 'h-[13px] w-[13px]' })],
                        ),
                    )
                    : null,
                row.original.status === 'cancelled' || !can('stock_adjustments.cancel')
                    ? null
                    : h(Tooltip, { label: 'Cancel opening stock' }, () =>
                          h(
                              'button',
                              {
                                  type: 'button',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-danger-bg hover:text-danger',
                                  'aria-label': 'Cancel opening stock',
                                  onClick: () => openCancel(row.original),
                              },
                              [h(Ban, { class: 'h-[13px] w-[13px]' })],
                          ),
                      ),
            ]),
    },
];
</script>

<template>
    <div>
        <PageHeader title="Opening Stock" description="Opening stock imports: the quantities you started with.">
            <Button v-if="hasOpenFiscalYear && can('opening_stock.import')" variant="primary" tone="purple" @click="importModal?.open()">
                <Upload class="size-4" />
                Import opening stock
            </Button>
        </PageHeader>

        <Card variant="panel" class="mb-4 bg-white">
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-[160px]">
                    <Label class="mb-1">From date (BS)</Label>
                    <NepaliDateInput v-model="dateFilter.from" @update:model-value="applyDateFilter" />
                </div>
                <div class="min-w-[160px]">
                    <Label class="mb-1">To date (BS)</Label>
                    <NepaliDateInput v-model="dateFilter.to" @update:model-value="applyDateFilter" />
                </div>
                <Button variant="secondary" tone="neutral" :loading="filtering" @click="applyDateFilter">
                    <Search class="size-4" />
                    Filter
                </Button>
            </div>
        </Card>

        <Card variant="panel" class="bg-white">
            <div v-if="openingBatches.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No opening stock imported in this date range</p>
            </div>
            <DataTable v-else :columns="columns" :data="openingBatches" :page-size="10" empty-message="No opening stock imports" />
        </Card>

        <Modal :open="!!cancelling" title="Cancel opening stock" size="compact" @update:open="onCancelOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submitCancel">
                <p class="text-sm text-text-muted">
                    This reverts the quantities and the ledger entry of this opening stock batch. This cannot be undone.
                </p>
                <div>
                    <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input v-model="cancelForm.reason" type="text" placeholder="Reason for cancellation" required />
                    <p v-if="cancelForm.errors.reason" class="mt-1 text-sm text-danger">{{ cancelForm.errors.reason }}</p>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancelling = null">Back</Button>
                <Button variant="primary" tone="purple" type="button" :disabled="cancelForm.processing" @click="submitCancel">
                    Confirm cancellation
                </Button>
            </template>
        </Modal>

        <OpeningStockImportModal ref="importModal" :stores="stores" :has-opening-stock-import="hasOpeningStockImport" />
    </div>
</template>
