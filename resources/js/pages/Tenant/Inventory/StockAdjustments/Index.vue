<script setup>
import { computed, h, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Ban, Plus, Printer, Search, SlidersHorizontal, X } from '@lucide/vue';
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
import { useToast } from '@/composables/useToast';
import { usePermissions } from '@/composables/usePermissions';
import { formatMoney, formatQuantity } from '@/lib/money.js';
import { formatBsDate } from '@/lib/format.js';
import Create from './Create.vue';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear } = useOpenFiscalYear();
const { can } = usePermissions();

const props = defineProps({
    stockAdjustments: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    correctionFiscalYear: { type: Object, default: null },
    // Server-side date window the list was built from; defaults to the open
    // fiscal year so the page never loads a tenant's whole history.
    filters: { type: Object, default: () => ({ from: null, to: null }) },
    // Branch picker of the create form (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const { branchColumns } = useBranchListColumn();

const page = usePage();
const { toast } = useToast();
useLayoutChrome('Stock Adjustments');

// Posting/cancelling redirects back to this same route + component, which
// Inertia re-renders in place without an onMounted re-run - watch the flash
// prop instead (same pattern as every other module in this app).
watch(
    () => page.props.flash?.status,
    (status) => {
        if (status) toast({ message: status, variant: 'success' });
    },
    { immediate: true },
);

const showCreateForm = ref(false);

// The form's option lists arrive with the list page, so re-request them when
// the form opens (an item or store added elsewhere would be missing).
// Fire-and-forget: the form shows at once, typed state is kept, and a second
// click while one is in flight does not stack another request.
let refreshingCreateOptions = false;

function refreshCreateOptions() {
    if (refreshingCreateOptions) return;
    refreshingCreateOptions = true;
    router.reload({
        only: ['items', 'stores', 'correctionFiscalYear'],
        preserveScroll: true,
        onFinish: () => (refreshingCreateOptions = false),
    });
}

function openCreateForm() {
    showCreateForm.value = true;
    refreshCreateOptions();
}

// The list is filtered on the server (the payload would otherwise grow
// without bound), so changing a date reloads the page rather than filtering
// in place.
const dateFilter = ref({ from: props.filters.from ?? '', to: props.filters.to ?? '' });

watch(
    () => props.filters,
    (filters) => {
        dateFilter.value = { from: filters.from ?? '', to: filters.to ?? '' };
    },
);

const filtering = ref(false);

function applyDateFilter() {
    router.get('/stock-adjustments', { from: dateFilter.value.from, to: dateFilter.value.to }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => (filtering.value = true),
        onFinish: () => (filtering.value = false),
    });
}

const showFilters = ref(false);

const activeFilterChips = computed(() => {
    const chips = [];

    if (props.filters.from) chips.push({ key: 'from', label: `From ${formatBsDate(props.filters.from)}` });
    if (props.filters.to) chips.push({ key: 'to', label: `To ${formatBsDate(props.filters.to)}` });

    return chips;
});

const hasActiveFilters = computed(() => !!(props.filters.from || props.filters.to));

function removeFilter(key) {
    dateFilter.value = { ...dateFilter.value, [key]: '' };
    applyDateFilter();
}

function clearFilters() {
    dateFilter.value = { from: '', to: '' };
    applyDateFilter();
}

const reasonLabels = {
    damage: 'Damage',
    lost: 'Lost',
    correction: 'Correction',
    found: 'Found',
    opening: 'Opening',
    other: 'Other',
};

/** Lines shown inline before the cell collapses to "+N more" - an opening-stock import can carry hundreds. */
const visibleLineCount = 3;

function lineLabel(line) {
    const sign = line.direction === 'in' ? '+' : '-';
    const reason = reasonLabels[line.reason_type] ?? line.reason_type;
    // Shows the unit the line was entered in (item 7) - the alternate
    // unit when one was picked, otherwise the item's own base unit -
    // so "2" never reads ambiguously against a base-unit quantity.
    const unit = line.item_unit?.name ?? line.item?.unit ?? '';
    return `${line.item?.name ?? '-'} (${sign}${formatQuantity(line.quantity)} ${unit} ${reason})`;
}

function linesSummary(adjustment) {
    if (!adjustment.lines?.length) return '-';
    const labels = adjustment.lines.map(lineLabel);
    const hiddenCount = labels.length - visibleLineCount;
    if (hiddenCount <= 0) return labels.join(', ');

    return h('span', { title: labels.join('\n') }, [
        labels.slice(0, visibleLineCount).join(', '),
        h('span', { class: 'ml-1 whitespace-nowrap font-semibold text-text-muted' }, `+${hiddenCount} more`),
    ]);
}

const cancelling = ref(null);
const cancelForm = useForm({ reason: '' });

function openCancel(adjustment) {
    cancelling.value = adjustment;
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

const columns = [
    {
        id: 'date',
        header: 'Date (BS)',
        numeric: false,
        // Bikram Sambat first: it is the date a Nepali user works in, and the
        // one the IRD reads. The AD date stays beside it as the
        // cross-reference (contract C8 / C9).
        cell: ({ row }) =>
            h('div', { class: 'whitespace-nowrap' }, [
                formatBsDate(row.original.date),
                h('span', { class: 'ml-1 text-text-faint' }, `(${String(row.original.date ?? '').slice(0, 10)})`),
            ]),
    },
    // Only for a multi-branch company viewing all branches.
    ...branchColumns(),
    {
        id: 'note',
        header: 'Note',
        numeric: false,
        cell: ({ row }) => row.original.note ?? '-',
    },
    {
        id: 'lines',
        header: 'Lines',
        numeric: false,
        cell: ({ row }) => linesSummary(row.original),
    },
    {
        id: 'total_value',
        header: 'Total value',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.total_value),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(
                'span',
                {
                    class:
                        row.original.status === 'cancelled'
                            ? 'text-danger font-semibold'
                            : 'text-success font-semibold',
                },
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
                    ? h(Tooltip, { label: 'Print adjustment' }, () =>
                        h(
                            'a',
                            {
                                href: `/stock-adjustments/${row.original.id}/print`,
                                target: '_blank',
                                rel: 'noopener',
                                class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                'aria-label': 'Print adjustment',
                            },
                            [h(Printer, { class: 'h-[13px] w-[13px]' })],
                        ),
                    )
                    : null,
                row.original.status === 'cancelled' || !can('stock_adjustments.cancel')
                    ? null
                    : h(Tooltip, { label: 'Cancel adjustment' }, () =>
                          h(
                              'button',
                              {
                                  type: 'button',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-danger-bg hover:text-danger',
                                  'aria-label': 'Cancel adjustment',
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
        <template v-if="showCreateForm">
            <Create
                :items="items"
                :stores="stores"
                :correction-fiscal-year="correctionFiscalYear"
                :branch-options="branchOptions"
                :default-branch-id="defaultBranchId"
                @cancel="showCreateForm = false"
                @posted="showCreateForm = false"
            />
        </template>

        <template v-else>
            <PageHeader title="Stock Adjustments" description="Stock adjustments: correct stock after a count, damage or loss.">
                <Button v-if="hasOpenFiscalYear && can('stock_adjustments.create')" variant="primary" tone="purple" @click="openCreateForm">
                    <Plus class="size-4" />
                    New adjustment
                </Button>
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
                <p v-if="stockAdjustments.length > 0" class="mb-3 text-xs text-text-muted" aria-live="polite">Showing {{ stockAdjustments.length }} adjustment(s) in this date range.</p>

                <div v-if="stockAdjustments.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <template v-if="hasActiveFilters">
                        <p class="text-sm font-semibold text-text-strong">No stock adjustments in this date range</p>
                        <Button variant="secondary" tone="neutral" @click="clearFilters">
                            <X class="size-4" />
                            Clear filters
                        </Button>
                    </template>
                    <template v-else>
                        <p class="text-sm font-semibold text-text-strong">No stock adjustments yet</p>
                        <p v-if="hasOpenFiscalYear && can('stock_adjustments.create')" class="text-xs text-text-muted">Record your first adjustment and it will be listed here.</p>
                        <Button v-if="hasOpenFiscalYear && can('stock_adjustments.create')" variant="primary" tone="purple" @click="openCreateForm">
                            <Plus class="size-4" />
                            New adjustment
                        </Button>
                    </template>
                </div>
                <DataTable v-else :columns="columns" :data="stockAdjustments" :page-size="10" empty-message="No stock adjustments" />
            </Card>
        </template>

        <Modal :open="!!cancelling" title="Cancel stock adjustment" size="compact" @update:open="onCancelOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submitCancel">
                <p class="text-sm text-text-muted">
                    This reverts the quantity impact of this adjustment. This cannot be undone.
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
    </div>
</template>
