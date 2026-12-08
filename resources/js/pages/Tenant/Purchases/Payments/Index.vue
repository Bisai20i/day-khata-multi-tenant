<script setup>
import { computed, h, reactive, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Ban, Plus } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import PaginatorNav from '@/components/ui/PaginatorNav.vue';
import Label from '@/components/ui/Label.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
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
    // A LengthAwarePaginator page (flags G-17).
    payments: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    suppliers: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    outstandingPurchases: { type: Array, default: () => [] },
    // Branch picker of the create form (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Active projects for the create form's optional project picker.
    projects: { type: Array, default: () => [] },
    // Applied date range (AD, YYYY-MM-DD) echoed back by the server.
    filters: { type: Object, default: () => ({ from: null, to: null }) },
});

const filterState = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
const filtering = ref(false);
const hasActiveFilters = computed(() => !!(props.filters.from || props.filters.to));

function visitList(params) {
    router.get(window.location.pathname, params, {
        preserveState: true,
        preserveScroll: true,
        onStart: () => (filtering.value = true),
        onFinish: () => (filtering.value = false),
    });
}

function applyFilters() {
    visitList({
        from: filterState.from || undefined,
        to: filterState.to || undefined,
    });
}

function clearFilters() {
    filterState.from = '';
    filterState.to = '';
    visitList({});
}

const { branchColumns } = useBranchListColumn();

const page = usePage();
const { toast } = useToast();
useLayoutChrome('Payments');

// UI mirrors of routes/tenant-payments.php; each route still enforces its key.
const { can } = usePermissions();
const canCreatePayment = computed(() => can('payments.create'));
const canCancelPayment = computed(() => can('payments.cancel'));

// Posting/cancelling redirects back to this same route + component, which
// Inertia re-renders in place without an onMounted re-run - watch the flash
// prop instead (same pattern as every other module in this app).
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
// the form opens (a supplier or account added elsewhere would be missing).
// Fire-and-forget: the form shows at once, typed state is kept, and a second
// click while one is in flight does not stack another request.
let refreshingCreateOptions = false;

function refreshCreateOptions() {
    if (refreshingCreateOptions) return;
    refreshingCreateOptions = true;
    router.reload({
        only: ['suppliers', 'bankAccounts', 'projects'],
        preserveScroll: true,
        onFinish: () => (refreshingCreateOptions = false),
    });
}

function openCreateForm() {
    showCreateForm.value = true;
    refreshCreateOptions();
}

const statusVariants = {
    posted: 'success',
    cancelled: 'danger',
};

const statusLabels = {
    posted: 'Posted',
    cancelled: 'Cancelled',
};

const cancelling = ref(null);
const cancelForm = useForm({ reason: '' });

function openCancel(payment) {
    cancelling.value = payment;
    cancelForm.reset();
    cancelForm.clearErrors();
}

function onCancelOpenChange(value) {
    if (!value) cancelling.value = null;
}

function submitCancel() {
    cancelForm.post(`/payments/${cancelling.value.id}/cancel`, {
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
        cell: ({ row }) => `${formatBsDate(row.original.date)} (${String(row.original.date).slice(0, 10)})`,
    },
    // Only for a multi-branch company viewing all branches.
    ...branchColumns(),
    {
        id: 'payment_number',
        header: 'Payment #',
        numeric: false,
        cell: ({ row }) => row.original.payment_number ?? '-',
    },
    {
        id: 'supplier',
        header: 'Supplier',
        numeric: false,
        // The payment's project, if any, reads as a muted second line.
        cell: ({ row }) =>
            row.original.project
                ? h('div', [
                      h('span', row.original.supplier?.name ?? '-'),
                      h('span', { class: 'block text-xs text-text-muted' }, `Project: ${row.original.project.code} - ${row.original.project.name}`),
                  ])
                : row.original.supplier?.name ?? '-',
    },
    {
        id: 'amount',
        header: 'Amount paid (Rs.)',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.amount),
    },
    {
        id: 'payment_mode',
        header: 'Paid by',
        numeric: false,
        cell: ({ row }) => (row.original.payment_mode === 'bank' ? 'Bank' : 'Cash'),
    },
    {
        id: 'allocated',
        header: 'Applied to bills (Rs.)',
        numeric: true,
        // Exact addition of the stored 2dp strings, not a float reduce.
        cell: ({ row }) => formatMoney(sumMoney(row.original.allocations.map((a) => a.amount))),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(Badge, { pill: true, variant: statusVariants[row.original.status] ?? 'neutral' }, () => statusLabels[row.original.status] ?? row.original.status),
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            row.original.status === 'posted' && canCancelPayment.value
                ? h(Tooltip, { label: 'Cancel this payment and reverse its entries' }, () =>
                      h(
                          'button',
                          {
                              type: 'button',
                              class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-danger-bg hover:text-danger',
                              'aria-label': `Cancel payment to ${row.original.supplier?.name ?? 'supplier'}`,
                              onClick: () => openCancel(row.original),
                          },
                          [h(Ban, { class: 'h-[13px] w-[13px]' })],
                      ),
                  )
                : '-',
    },
];
</script>

<template>
    <div>
        <template v-if="showCreateForm">
            <Create
                :suppliers="suppliers"
                :bank-accounts="bankAccounts"
                :outstanding-purchases="outstandingPurchases"
                :branch-options="branchOptions"
                :default-branch-id="defaultBranchId"
                :projects="projects"
                @cancel="showCreateForm = false"
                @posted="showCreateForm = false"
            />
        </template>

        <template v-else>
            <PageHeader title="Supplier payments" description="Money paid to suppliers against their bills. Cancel a payment entered in error.">
                <Button v-if="hasOpenFiscalYear && canCreatePayment" variant="primary" tone="purple" @click="openCreateForm">
                    <Plus class="size-4" aria-hidden="true" />
                    New payment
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
                    <Button variant="secondary" tone="neutral" :loading="filtering" @click="applyFilters">Filter</Button>
                    <Button v-if="hasActiveFilters || filterState.from || filterState.to" variant="secondary" tone="neutral" type="button" @click="clearFilters">
                        Clear
                    </Button>
                </div>
                <p v-if="page.props.errors?.from || page.props.errors?.to" class="mt-2 text-sm text-danger" role="alert">
                    {{ page.props.errors.from ?? page.props.errors.to }}
                </p>
            </Card>

            <Card variant="panel" class="bg-white">
                <div v-if="payments.data.length === 0 && hasActiveFilters" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-semibold text-text-strong">No payments match these dates</p>
                    <Button variant="secondary" tone="neutral" type="button" @click="clearFilters">Clear filters</Button>
                </div>
                <div v-else-if="payments.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-semibold text-text-strong">No payments yet</p>
                    <p v-if="hasOpenFiscalYear && canCreatePayment" class="text-xs text-text-muted">Record the first payment you made to a supplier and it will be listed here.</p>
                    <Button v-if="hasOpenFiscalYear && canCreatePayment" variant="primary" tone="purple" @click="openCreateForm">
                        <Plus class="size-4" aria-hidden="true" />
                        New payment
                    </Button>
                </div>
                <template v-else>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <p class="text-xs text-text-muted" aria-live="polite">Showing {{ payments.from }}–{{ payments.to }} of {{ payments.total }}</p>
                    </div>
                    <DataTable :columns="columns" :data="payments.data" :page-size="Math.max(payments.data.length, 1)" empty-message="No payments yet" />
                    <PaginatorNav :paginator="payments" label="Payments pagination" />
                </template>
            </Card>
        </template>

        <Modal :open="!!cancelling" title="Cancel payment" size="compact" @update:open="onCancelOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submitCancel">
                <p class="text-sm text-text-muted">
                    Cancelling this payment posts a reversing entry and reopens the supplier bills it was applied to. This cannot be undone.
                </p>
                <div>
                    <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input v-model="cancelForm.reason" type="text" maxlength="500" placeholder="e.g. Entered wrong amount" required />
                    <p v-if="cancelForm.errors.reason" class="mt-1 text-sm text-danger">{{ cancelForm.errors.reason }}</p>
                </div>
            </form>

            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancelling = null">Keep payment</Button>
                <Button variant="primary" tone="purple" type="button" :loading="cancelForm.processing" @click="submitCancel">
                    Cancel this payment
                </Button>
            </template>
        </Modal>
    </div>
</template>
