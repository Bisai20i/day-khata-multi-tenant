<script setup>
import { computed, h, ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { Ban, Download, Eye, FileText, HandCoins, Plus, Printer } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import PurchaseStatusCell from '@/components/purchases/PurchaseStatusCell.vue';
import Modal from '@/components/ui/Modal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import RowActions from '@/components/ui/RowActions.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import Label from '@/components/ui/Label.vue';
import { useToast } from '@/composables/useToast';
import { formatMoney } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import CapitalPurchaseSettleModal from '@/components/purchases/CapitalPurchaseSettleModal.vue';
import CapitalPurchaseViewModal from '@/components/purchases/CapitalPurchaseViewModal.vue';
import Create from './Create.vue';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchListColumn } from '@/composables/useBranchListColumn';

defineOptions({ layout: AppLayout });

const { hasOpenFiscalYear } = useOpenFiscalYear();

const props = defineProps({
    capitalPurchases: { type: Array, default: () => [] },
    canCancel: { type: Boolean, default: false },
    // Exact SQL sum over every capital purchase (item 8, "totals row") -
    // never a page's worth of client-side addition.
    totals: {
        type: Object,
        default: () => ({ total: '0.00' }),
    },
    suppliers: { type: Array, default: () => [] },
    // Areas for the create form's quick-add supplier (Area::options()).
    areas: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    defaultVatRate: { type: String, default: '13.00' },
    // Round Off settings of the create form: { round_off_enabled, round_off_precision }.
    settings: { type: Object, default: () => ({ round_off_enabled: false, round_off_precision: '1' }) },
    depreciationCategories: { type: Array, default: () => [] },
    depreciationMethods: { type: Array, default: () => [] },
    // Branch picker of the settlement and create forms (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Project picker of the create form: active projects only.
    projects: { type: Array, default: () => [] },
    // Project picker of the settlement form: active projects plus any (since
    // closed) project a listed bill carries, so it can default to its bill's.
    settlementProjects: { type: Array, default: () => [] },
});

const page = usePage();

// Plan 12, BR12: a branch column only for a multi-branch company viewing all
// branches; the server narrows the list (and totals, export) to the switcher.
const { branchColumns } = useBranchListColumn();
const { toast } = useToast();
useLayoutChrome('Capital & Service Purchases');

// UI mirrors of routes/tenant-purchase.php (bill cancel comes from the
// server's canCancel prop); each route still enforces its own key.
const { can } = usePermissions();
const canCreateCapitalPurchase = computed(() => can('capital_purchases.create'));
const canPrintCapitalPurchase = computed(() => can('capital_purchases.print'));
const canExportCapitalPurchases = computed(() => can('capital_purchases.export'));
const canSettle = computed(() => can('capital_purchase_settlements.create'));
const canCancelSettlement = computed(() => can('capital_purchase_settlements.cancel'));
const canPrintVoucher = computed(() => can('journal_vouchers.print'));

// Store/cancel both redirect back to this same route + component, which
// Inertia re-renders in place without an onMounted re-run - watch flash
// status instead (same pattern as Purchases/Index.vue).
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
const activeTypeFilter = ref('all');
const capitalCount = computed(() => props.capitalPurchases.filter((p) => p.type === 'capital').length);
const serviceCount = computed(() => props.capitalPurchases.filter((p) => p.type === 'service').length);
const filteredCapitalPurchases = computed(() => {
    if (activeTypeFilter.value === 'all') return props.capitalPurchases;
    return props.capitalPurchases.filter((p) => p.type === activeTypeFilter.value);
});

const typeLabels = {
    capital: 'Capital',
    service: 'Service',
};

const paymentModeLabels = {
    cash: 'Cash',
    bank: 'Bank',
    partial: 'Partial',
    credit: 'Credit',
};

const viewing = ref(null);

const cancelling = ref(null);
const reasonForm = useForm({ reason: '' });

function openCancel(capitalPurchase) {
    cancelling.value = capitalPurchase;
    reasonForm.reset();
    reasonForm.clearErrors();
}

function onCancelModalOpenChange(value) {
    if (!value) cancelling.value = null;
}

function submitCancel() {
    reasonForm.post(`/capital-purchases/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
        },
    });
}

// Later settlements (audit CS-01): pay off the outstanding part of a credit
// bill (CapitalPurchaseSettleModal), and (with capital_purchase_settlements.cancel)
// cancel a settlement again.
const settling = ref(null);

function openSettle(capitalPurchase) {
    settling.value = capitalPurchase;
}

const cancellingSettlement = ref(null);
const settlementReasonForm = useForm({ reason: '' });

function openCancelSettlement(settlement) {
    cancellingSettlement.value = settlement;
    settlementReasonForm.reset();
    settlementReasonForm.clearErrors();
}

function submitCancelSettlement() {
    settlementReasonForm.post(`/capital-purchases/settlements/${cancellingSettlement.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancellingSettlement.value = null;
            settling.value = null;
        },
    });
}

function lineSummary(capitalPurchase) {
    return capitalPurchase.lines.map((line) => line.account?.name).filter(Boolean).join(', ');
}

const columns = [
    {
        id: 'date',
        header: 'Date (BS)',
        numeric: false,
        cell: ({ row }) => formatBsDate(row.original.date),
    },
    {
        id: 'bill_number',
        header: 'Supplier bill no.',
        numeric: false,
        cell: ({ row }) => row.original.bill_number ?? '-',
    },
    {
        id: 'type',
        header: 'Type',
        numeric: false,
        cell: ({ row }) => typeLabels[row.original.type] ?? row.original.type,
    },
    {
        id: 'supplier',
        header: 'Supplier',
        numeric: false,
        cell: ({ row }) => row.original.supplier?.name ?? '-',
    },
    ...branchColumns(),
    {
        id: 'accounts',
        header: 'Accounts',
        numeric: false,
        cell: ({ row }) => lineSummary(row.original) || '-',
    },
    {
        id: 'payment_mode',
        header: 'Paid by',
        numeric: false,
        cell: ({ row }) => paymentModeLabels[row.original.payment_mode] ?? row.original.payment_mode,
    },
    {
        id: 'total',
        header: 'Total (Rs.)',
        numeric: true,
        // The stored total, written once by the server's calculator.
        cell: ({ row }) => formatMoney(row.original.total),
    },
    {
        id: 'outstanding',
        header: 'Outstanding (Rs.)',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.outstanding_amount ?? '0.00'),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) => h(PurchaseStatusCell, { document: row.original, pill: true }),
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) => {
            const moreActions = moreActionsFor(row.original);

            return h('div', { class: 'flex items-center gap-2' }, [
                h(Tooltip, { label: 'View purchase' }, () =>
                    h(
                        'button',
                        {
                            type: 'button',
                            class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                            'aria-label': 'View purchase',
                            onClick: () => (viewing.value = row.original),
                        },
                        [h(Eye, { class: 'h-[13px] w-[13px]' })],
                    ),
                ),
                canPrintCapitalPurchase.value
                    ? h(Tooltip, { label: 'Print this bill' }, () =>
                          h(
                              'a',
                              {
                                  href: `/capital-purchases/${row.original.id}/print`,
                                  target: '_blank',
                                  rel: 'noopener',
                                  class: 'flex h-[26px] w-[26px] items-center justify-center bg-bg-subtle text-text-faint transition-colors duration-150 hover:bg-primary-tint hover:text-primary',
                                  'aria-label': 'Print this bill',
                              },
                              [h(Printer, { class: 'h-[13px] w-[13px]' })],
                          ),
                      )
                    : null,
                moreActions.length > 0
                    ? h(
                          RowActions,
                          { canEdit: false, canDelete: false },
                          {
                              more: () =>
                                  moreActions.map((action) =>
                                      h(
                                          DropdownMenuItem,
                                          action.href
                                              ? { key: action.label, as: 'a', href: action.href, target: '_blank', rel: 'noopener', title: action.title }
                                              : { key: action.label, title: action.title, onSelect: action.run },
                                          () => [h(action.icon, { class: 'size-3.5', 'aria-hidden': 'true' }), action.label],
                                      ),
                                  ),
                          },
                      )
                    : null,
            ]);
        },
    },
];

/**
 * The row actions shown under the "More" button, filtered by permission and
 * by the bill's state; Print sits beside it as an inline icon, since every
 * bill prints, live or cancelled (flags G-01). Only a credit bill owes
 * anything later: "partial" is an exact cash + bank split of the whole total
 * (CONTRACTS C3).
 */
function moreActionsFor(purchase) {
    const isPosted = purchase.status === 'posted';

    return [
        purchase.journal_voucher_id && canPrintVoucher.value && {
            // Branch-series vouchers (per-branch numbering) carry their series code.
            label: `Voucher #${purchase.journal_voucher?.series_branch?.series_code ? `${purchase.journal_voucher.series_branch.series_code}-` : ''}${purchase.journal_voucher?.voucher_number ?? purchase.journal_voucher_id}`,
            icon: FileText,
            href: `/journal-vouchers/${purchase.journal_voucher_id}/print`,
        },
        isPosted && purchase.supplier_id && purchase.payment_mode === 'credit' && canSettle.value && {
            label: 'Settle',
            title: 'Record a payment, or review payments made, against this bill',
            icon: HandCoins,
            run: () => openSettle(purchase),
        },
        isPosted && props.canCancel && {
            label: 'Cancel',
            title: 'Cancel this purchase and reverse its entries',
            icon: Ban,
            run: () => openCancel(purchase),
        },
    ].filter(Boolean);
}
</script>

<template>
    <div class="flex min-h-full flex-col">
        <template v-if="showCreateForm">
            <Create
                :suppliers="suppliers"
                :areas="areas"
                :accounts="accounts"
                :bank-accounts="bankAccounts"
                :stores="stores"
                :default-vat-rate="defaultVatRate"
                :round-off-enabled="!!settings.round_off_enabled"
                :round-off-precision="String(settings.round_off_precision ?? '1')"
                :depreciation-categories="depreciationCategories"
                :depreciation-methods="depreciationMethods"
                :branch-options="branchOptions"
                :default-branch-id="defaultBranchId"
                :projects="projects"
                @cancel="showCreateForm = false"
                @posted="showCreateForm = false"
            />
        </template>

        <template v-else>
            <PageHeader title="Capital & Service Purchases" description="Long-term assets and service expenses you bought. Cancel one that was posted in error.">
                <Button v-if="hasOpenFiscalYear && canCreateCapitalPurchase" variant="primary" tone="purple" @click="showCreateForm = true">
                    <Plus class="size-4" aria-hidden="true" />
                    New capital / service purchase
                </Button>
            </PageHeader>

            <Card variant="panel" class="bg-white">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b-[1.5px] border-border pb-2">
                    <div class="flex items-center gap-1">
                        <button
                            type="button"
                            :class="['px-3 py-1.5 text-xs font-bold border-b-2 transition-colors', activeTypeFilter === 'all' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-base']"
                            @click="activeTypeFilter = 'all'"
                        >
                            All Types ({{ capitalPurchases.length }})
                        </button>
                        <button
                            type="button"
                            :class="['px-3 py-1.5 text-xs font-bold border-b-2 transition-colors', activeTypeFilter === 'capital' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-base']"
                            @click="activeTypeFilter = 'capital'"
                        >
                            Capital ({{ capitalCount }})
                        </button>
                        <button
                            type="button"
                            :class="['px-3 py-1.5 text-xs font-bold border-b-2 transition-colors', activeTypeFilter === 'service' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-base']"
                            @click="activeTypeFilter = 'service'"
                        >
                            Service ({{ serviceCount }})
                        </button>
                    </div>
                    <div v-if="canExportCapitalPurchases" class="flex items-center gap-2">
                        <a href="/capital-purchases/export">
                            <Button variant="secondary" tone="neutral" type="button">
                                <Download class="size-4" />
                                Export
                            </Button>
                        </a>
                    </div>
                </div>

                <div v-if="capitalPurchases.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-semibold text-text-strong">No capital purchases yet</p>
                    <p v-if="hasOpenFiscalYear && canCreateCapitalPurchase" class="text-xs text-text-muted">Record the first asset or service bill you received and it will be listed here.</p>
                    <Button v-if="hasOpenFiscalYear && canCreateCapitalPurchase" variant="primary" tone="purple" @click="showCreateForm = true">
                        <Plus class="size-4" aria-hidden="true" />
                        New capital / service purchase
                    </Button>
                </div>
                <DataTable v-else :columns="columns" :data="filteredCapitalPurchases" :page-size="10" empty-message="No capital purchases yet" />

                <!-- Server-computed SQL sum over every capital purchase
                     (item 8, "totals row"). -->
                <div class="mt-3 border-t-[1.5px] border-border pt-3 text-sm">
                    <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Total of all capital & service purchases (Rs.)</p>
                    <p class="font-bold text-text-strong">{{ formatMoney(totals.total) }}</p>
                </div>
            </Card>
        </template>

        <CapitalPurchaseViewModal :capital-purchase="viewing" :accounts="bankAccounts" @close="viewing = null" />

        <CapitalPurchaseSettleModal
            :capital-purchase="settling"
            :accounts="bankAccounts"
            :can-cancel-settlement="canCancelSettlement"
            :branch-options="branchOptions"
            :default-branch-id="defaultBranchId"
            :projects="settlementProjects"
            @close="settling = null"
            @cancel-settlement="openCancelSettlement"
        />

        <Modal
            :open="!!cancellingSettlement"
            title="Cancel settlement"
            size="compact"
            @update:open="(value) => { if (!value) cancellingSettlement = null; }"
        >
            <div v-if="cancellingSettlement" class="flex flex-col gap-4">
                <p class="text-sm text-text-muted">
                    Cancelling the settlement of Rs. {{ formatMoney(cancellingSettlement.amount) }} posts a reversing entry and makes the amount outstanding again.
                </p>
                <div>
                    <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input v-model="settlementReasonForm.reason" type="text" maxlength="500" placeholder="Reason for cancellation" required />
                    <p v-if="settlementReasonForm.errors.reason" class="mt-1 text-sm text-danger">{{ settlementReasonForm.errors.reason }}</p>
                </div>
            </div>
            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancellingSettlement = null">Keep settlement</Button>
                <Button variant="primary" tone="purple" type="button" :loading="settlementReasonForm.processing" @click="submitCancelSettlement">
                    Cancel this settlement
                </Button>
            </template>
        </Modal>

        <Modal
            :open="!!cancelling"
            title="Cancel capital purchase"
            size="compact"
            @update:open="onCancelModalOpenChange"
        >
            <div v-if="cancelling" class="flex flex-col gap-4">
                <p class="text-sm text-text-muted">
                    Cancelling the capital purchase of {{ formatMoney(cancelling.total) }} posts a reversing entry. This cannot be undone.
                </p>
                <div>
                    <Label class="mb-1">Reason <span class="text-danger">*</span></Label>
                    <Input v-model="reasonForm.reason" type="text" maxlength="500" placeholder="Reason for cancellation" required />
                    <p v-if="reasonForm.errors.reason" class="mt-1 text-sm text-danger">{{ reasonForm.errors.reason }}</p>
                </div>
            </div>

            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="cancelling = null">Keep purchase</Button>
                <Button variant="primary" tone="purple" type="button" :loading="reasonForm.processing" @click="submitCancel">
                    Cancel this purchase
                </Button>
            </template>
        </Modal>
    </div>
</template>
