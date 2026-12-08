<script setup>
import { computed, h, reactive, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Ban, Plus, Printer, Search, X } from '@lucide/vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import Badge from '@/components/ui/Badge.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Label from '@/components/ui/Label.vue';
import { useToast } from '@/composables/useToast';
import { formatMoney, sumMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import Create from './Create.vue';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear } = useOpenFiscalYear();

const props = defineProps({
    receipts: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    // Applied date range (BS-picked, stored as ISO dates).
    filters: { type: Object, default: () => ({ from: null, to: null }) },
    customers: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    outstandingSales: { type: Array, default: () => [] },
    // Active projects for the create form's optional Project field.
    projects: { type: Array, default: () => [] },
    // Branch picker of the create form (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const { branchColumns } = useBranchListColumn();

const page = usePage();
const { toast } = useToast();
useLayoutChrome('Receipts');

// Store/cancel both redirect back to this same route + component, which
// Inertia re-renders in place without an onMounted re-run - watch flash
// status instead (same pattern as FixedAssets/Index.vue).
// The flash object is watched, not its text: cancelling two documents in a row
// flashes the very same string, which alone would not toast the second time.
watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.status) toast({ message: flash.status, variant: 'success' });
    },
    { immediate: true },
);

const showCreateForm = ref(false);

// The form's option lists arrive with the list page, so re-request them when
// the form opens (a customer or account added elsewhere would be missing).
// Fire-and-forget: the form shows at once, typed state is kept, and a second
// click while one is in flight does not stack another request.
let refreshingCreateOptions = false;

function refreshCreateOptions() {
    if (refreshingCreateOptions) return;
    refreshingCreateOptions = true;
    router.reload({
        only: ['customers', 'accounts', 'projects', 'outstandingSales'],
        preserveScroll: true,
        onFinish: () => (refreshingCreateOptions = false),
    });
}

function openCreateForm() {
    showCreateForm.value = true;
    refreshCreateOptions();
}

const filterState = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
const filtering = ref(false);
const hasActiveFilters = computed(() => !!(props.filters.from || props.filters.to));

function applyFilters() {
    router.get(
        window.location.pathname,
        { from: filterState.from || undefined, to: filterState.to || undefined },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (filtering.value = true),
            onFinish: () => (filtering.value = false),
        },
    );
}

function clearFilters() {
    filterState.from = '';
    filterState.to = '';
    applyFilters();
}

const cancelling = ref(null);
const cancelForm = useForm({ reason: '' });

function openCancel(receipt) {
    cancelling.value = receipt;
    cancelForm.reset();
    cancelForm.clearErrors();
}

function onCancelOpenChange(value) {
    if (!value) cancelling.value = null;
}

function submitCancel() {
    cancelForm.post(`/receipts/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
        },
    });
}

const { can } = usePermissions();

const columns = [
    {
        id: 'date',
        header: 'Date',
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.date),
    },
    // Only for a multi-branch company viewing all branches.
    ...branchColumns(),
    {
        id: 'customer',
        header: 'Customer',
        numeric: false,
        // The receipt's project (if any) sits under the customer's name.
        cell: ({ row }) => {
            const name = row.original.customer?.name ?? '-';
            const project = row.original.project;

            if (!project) {
                return name;
            }

            return h('div', [
                h('span', name),
                h('span', { class: 'block text-[11px] text-text-faint' }, `Project: ${project.code ? `${project.code} - ${project.name}` : project.name}`),
            ]);
        },
    },
    {
        id: 'amount',
        header: 'Amount',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.amount),
    },
    {
        id: 'mode',
        header: 'Mode',
        numeric: false,
        cell: ({ row }) => row.original.payment_mode.charAt(0).toUpperCase() + row.original.payment_mode.slice(1),
    },
    {
        id: 'allocated',
        header: 'Allocated',
        numeric: true,
        cell: ({ row }) => formatMoney(sumMoney((row.original.allocations ?? []).map((allocation) => allocation.amount))),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(Badge, { variant: row.original.status === 'cancelled' ? 'neutral' : 'success', pill: true }, () =>
                row.original.status === 'cancelled' ? 'Cancelled' : 'Posted',
            ),
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            h('div', { class: 'flex items-center gap-1' }, [
                // Every receipt prints, live or cancelled (flags G-07), for a
                // user holding receipts.print.
                can('receipts.print')
                    ? h(Tooltip, { label: 'Print receipt' }, () =>
                          h(
                              'a',
                              {
                                  href: `/receipts/${row.original.id}/print`,
                                  target: '_blank',
                                  rel: 'noopener',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                  'aria-label': `Print receipt from ${row.original.customer?.name ?? 'customer'}`,
                              },
                              [h(Printer, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
                // Cancelling reverses money already collected, so the route
                // needs receipts.cancel (C5): do not offer a button that would 403.
                row.original.status === 'posted' && can('receipts.cancel')
                    ? h(Tooltip, { label: 'Cancel receipt (posts a reversing entry)' }, () =>
                          h(
                              'button',
                              {
                                  type: 'button',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-danger-bg hover:text-danger',
                                  'aria-label': `Cancel receipt from ${row.original.customer?.name ?? 'customer'}`,
                                  onClick: () => openCancel(row.original),
                              },
                              [h(Ban, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
            ]),
    },
];
</script>

<template>
    <div>
        <template v-if="showCreateForm">
            <Create
                :customers="customers"
                :accounts="accounts"
                :outstanding-sales="outstandingSales"
                :projects="projects"
                :branch-options="branchOptions"
                :default-branch-id="defaultBranchId"
                @cancel="showCreateForm = false"
                @posted="showCreateForm = false"
            />
        </template>

        <template v-else>
            <PageHeader
                title="Receipts"
                description="Money received from customers. Each receipt reduces what the customer owes you and can be matched to their unpaid bills."
            >
                <Button v-if="hasOpenFiscalYear && can('receipts.create')" variant="primary" tone="purple" @click="openCreateForm">
                    <Plus class="size-4" aria-hidden="true" />
                    New receipt
                </Button>
            </PageHeader>

            <Card variant="panel" class="mb-4 bg-white">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[160px]">
                        <Label class="mb-1">From date (BS)</Label>
                        <NepaliDateInput v-model="filterState.from" />
                    </div>
                    <div class="min-w-[160px]">
                        <Label class="mb-1">To date (BS)</Label>
                        <NepaliDateInput v-model="filterState.to" />
                    </div>
                    <Button variant="secondary" tone="neutral" type="button" :loading="filtering" @click="applyFilters">
                        <Search class="size-4" />
                        Filter
                    </Button>
                    <Button v-if="hasActiveFilters || filterState.from || filterState.to" variant="secondary" tone="neutral" type="button" @click="clearFilters">
                        <X class="size-4" />
                        Clear
                    </Button>
                </div>
                <p v-if="page.props.errors?.from || page.props.errors?.to" class="mt-2 text-sm text-danger" role="alert">
                    {{ page.props.errors.from ?? page.props.errors.to }}
                </p>
            </Card>

            <Card variant="panel" class="bg-white">
                <div v-if="receipts.data.length > 0" class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-text-muted" aria-live="polite">Showing {{ receipts.from }}–{{ receipts.to }} of {{ receipts.total }}</p>
                </div>

                <div v-if="receipts.data.length === 0 && hasActiveFilters" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-semibold text-text-strong">No receipts match these dates</p>
                    <Button variant="secondary" tone="neutral" type="button" @click="clearFilters">
                        <X class="size-4" />
                        Clear filters
                    </Button>
                </div>
                <div v-else-if="receipts.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-semibold text-text-strong">No receipts yet</p>
                    <p class="text-xs text-text-muted">Record money received from a customer and it will be listed here.</p>
                    <Button v-if="hasOpenFiscalYear && can('receipts.create')" variant="primary" tone="purple" @click="openCreateForm">
                        <Plus class="size-4" aria-hidden="true" />
                        New receipt
                    </Button>
                </div>
                <DataTable
                    v-else
                    :columns="columns"
                    :data="receipts.data"
                    :page-size="Math.max(receipts.data.length, 1)"
                    empty-message="No receipts"
                />

                <nav v-if="receipts.data.length > 0 && receipts.last_page > 1" aria-label="Receipts pagination" class="mt-3 flex items-center justify-end gap-2">
                    <Link
                        v-if="receipts.prev_page_url"
                        :href="receipts.prev_page_url"
                        preserve-state
                        preserve-scroll
                        aria-label="Previous page"
                        class="inline-flex items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-muted transition-colors duration-150 ease-out hover:border-primary hover:text-primary"
                    >
                        Previous
                    </Link>
                    <span v-else aria-disabled="true" class="inline-flex cursor-not-allowed items-center border-[1.5px] border-border bg-white px-3 py-1.5 text-xs font-semibold text-text-faint opacity-40">Previous</span>
                    <span class="text-xs text-text-muted" aria-current="page">Page {{ receipts.current_page }} of {{ receipts.last_page }}</span>
                    <Link
                        v-if="receipts.next_page_url"
                        :href="receipts.next_page_url"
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
        </template>

        <Modal :open="!!cancelling" title="Cancel receipt" size="compact" @update:open="onCancelOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submitCancel">
                <p class="text-sm text-text-muted">
                    This posts a reversing entry: the customer owes you this amount again and any bills it was matched to become unpaid. This cannot be undone.
                </p>
                <div>
                    <Label for="receipt-cancel-reason" class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input id="receipt-cancel-reason" v-model="cancelForm.reason" type="text" placeholder="e.g. Entered wrong amount" maxlength="500" required />
                    <p v-if="cancelForm.errors.reason" class="mt-1 text-sm text-danger" role="alert">{{ cancelForm.errors.reason }}</p>
                </div>
            </form>

            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancelling = null">Keep receipt</Button>
                <Button variant="primary" tone="purple" type="button" :disabled="cancelForm.processing" :loading="cancelForm.processing" @click="submitCancel">
                    Cancel receipt
                </Button>
            </template>
        </Modal>
    </div>
</template>
