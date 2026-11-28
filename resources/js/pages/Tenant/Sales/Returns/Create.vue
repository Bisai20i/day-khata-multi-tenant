<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import SaleReturnCreateHeaderCard from '@/components/sales/SaleReturnCreateHeaderCard.vue';
import SaleReturnCreateLinkedLines from '@/components/sales/SaleReturnCreateLinkedLines.vue';
import SaleReturnCreateRefundFields from '@/components/sales/SaleReturnCreateRefundFields.vue';
import SaleReturnCreateSalePicker from '@/components/sales/SaleReturnCreateSalePicker.vue';
import SaleReturnCreateTotalsBar from '@/components/sales/SaleReturnCreateTotalsBar.vue';
import SaleReturnCreateUnlinkedFields from '@/components/sales/SaleReturnCreateUnlinkedFields.vue';
import { useSaleReturnCreateGate } from '@/composables/useSaleReturnCreateGate';
import { useSaleReturnCreateLinked } from '@/composables/useSaleReturnCreateLinked';
import { useSaleReturnCreateRefund } from '@/composables/useSaleReturnCreateRefund';
import { useSaleReturnCreateSalePicker } from '@/composables/useSaleReturnCreateSalePicker';
import { useSaleReturnCreateUnlinked } from '@/composables/useSaleReturnCreateUnlinked';
import { useSaleReturnServerErrors } from '@/composables/useSaleReturnServerErrors';
import { todayInKathmandu } from '@/lib/format';
import { useConfirm } from '@/composables/useConfirm';
import { useDocumentBranchStore } from '@/composables/useDocumentBranchStore';

const props = defineProps({
    // A length-aware paginator of sale summaries, searched server-side: the
    // page used to ship every posted sale with all of its lines.
    sales: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, prev_page_url: null, next_page_url: null }),
    },
    // The picked sale with its returnable lines and their C6 components,
    // pulled on demand (an Inertia optional prop).
    selectedSale: { type: Object, default: null },
    refundAccounts: { type: Array, default: () => [] },
    // Active projects (cost centres): { id, code, name }. A linked return
    // defaults to its sale's project (selectedSale.project_id / .project).
    projects: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    saleSearch: { type: String, default: '' },
    // Unlinked mode only: the goods are priced here the way a fresh sale
    // would price them, so this form needs the same item picker and the same
    // company VAT rate Sales/Create.vue uses.
    items: { type: Array, default: () => [] },
    customers: { type: Array, default: () => [] },
    walkInCustomerId: { type: Number, default: null },
    invoiceSettings: { type: Object, default: () => ({ default_vat_rate: '13.00' }) },
    // 'post' posts a return immediately (the original one-step flow); 'request'
    // submits it as a pending request instead - nothing posts until a second
    // person approves it from the Pending Requests section on the Index page
    // (see SalesReturn::request()'s docblock). 'unlinked' is a return with no
    // bill this system ever issued to point at (audit section 3 "Sales") -
    // see SalesReturn::postUnlinked(): the lines name an item and a rate
    // directly, VAT is the company rate, and it always posts straight away.
    mode: { type: String, default: 'post' },
    // Unlinked mode's branch picker (BranchFormOptions::props()); empty
    // unless the company runs several branches.
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const emit = defineEmits(['cancel', 'posted']);
const { confirm } = useConfirm();

const { saleRows, searchTerm, searching, searchSales, goToPage, pickSale, clearSale } = useSaleReturnCreateSalePicker(props);

const isUnlinked = computed(() => props.mode === 'unlinked');

const form = useForm({
    date: todayInKathmandu(),
    reason: '',
    refund_account_id: null,
    // The optional cash+bank split refund (audit section 4 polish): blank
    // means "no split", which keeps the original single-account behaviour.
    refund_cash_amount: '',
    refund_bank_amount: '',
    store_id: null,
    customer_id: null,
    project_id: null,
    // Unlinked returns only: a PAN return carries no VAT at all.
    non_taxable: false,
});

// A linked return starts on its sale's project; the user may change or clear it.
watch(
    () => props.selectedSale?.id ?? null,
    () => {
        form.project_id = props.selectedSale?.project_id ?? null;
        // A refusal of the previous invoice must not follow the user to the next one.
        form.clearErrors('sale_id');
    },
    { immediate: true },
);

// Active projects, plus the sale's own project when it is no longer active,
// so the default still shows by name.
const projectOptions = computed(() => {
    const projects = [...props.projects];
    const saleProject = isUnlinked.value ? null : props.selectedSale?.project;

    if (saleProject && !projects.some((project) => project.id === saleProject.id)) {
        projects.push(saleProject);
    }

    return [
        { value: null, label: 'No project' },
        ...projects.map((project) => ({ value: project.id, label: project.code ? `${project.code} - ${project.name}` : project.name })),
    ];
});

const {
    unlinkedLines,
    itemOptions,
    customerOptions,
    unitOptionsFor,
    unitLabelFor,
    addUnlinkedLine,
    removeUnlinkedLine,
    onUnlinkedItemPicked,
    unlinkedPayloadLines,
    unlinkedTotals,
    hasIncompleteLine,
    incompleteLineCount,
    unlinkedLineErrors,
} = useSaleReturnCreateUnlinked(props, form);

const { quantities, bonusQuantities, credits, bonuses, lineErrors, totals, payloadLines } = useSaleReturnCreateLinked(props, form);

const { bannerEl, formEl, linkedLineErrors, revealServerError } = useSaleReturnServerErrors(form, payloadLines);

// Branches (plan 12, BR12). An unlinked return picks its branch and the
// store follows it. A linked return has no picker: it always lands in its
// sale's branch (shown read-only), so its store dropdown offers only that
// branch's stores. The mode is fixed for the life of this form.
const unlinkedBranch = props.mode === 'unlinked'
    ? useDocumentBranchStore({
          branchOptions: () => props.branchOptions,
          defaultBranchId: () => props.defaultBranchId,
          stores: () => props.stores,
          getStoreId: () => form.store_id,
          setStoreId: (id) => {
              form.store_id = id;
          },
      })
    : null;
const branchId = unlinkedBranch?.branchId ?? ref(null);
const showBranchPicker = computed(() => unlinkedBranch?.showPicker.value === true);
const withBranch = (data) => (unlinkedBranch ? unlinkedBranch.withBranch(data) : data);

const storeOptions = computed(() => {
    const saleBranchId = props.selectedSale?.branch_id ?? null;
    let stores = props.stores;

    if (unlinkedBranch) {
        stores = unlinkedBranch.storeChoices.value;
    } else if (saleBranchId !== null) {
        stores = props.stores.filter((store) => store.branch_id === saleBranchId);
    }

    return stores.map((store) => ({ value: store.id, label: store.name }));
});

/**
 * What a refund would have to pay out: the credit note total less any TDS
 * reversed on a linked return (that share never reaches the customer's
 * account), or simply the total on an unlinked one, which carries no TDS.
 * This is the exact amount SalesReturn::postRefund() splits, so the check
 * below and the server's assertExactSplit() agree to the paisa (C3).
 */
const refundDue = computed(() => {
    if (isUnlinked.value) {
        return unlinkedTotals.value && !unlinkedTotals.value.error ? unlinkedTotals.value.total : '0.00';
    }

    return totals.value.credited;
});

const { refundAccountOptions, hasRefundSplit, refundSplitError, refundPayload } = useSaleReturnCreateRefund(props, form, refundDue);

const submitUrl = computed(() => {
    if (props.mode === 'request') return '/sales-returns/request';
    if (props.mode === 'unlinked') return '/sales-returns/unlinked';

    return '/sales-returns';
});

const heading = computed(() => {
    if (props.mode === 'request') return 'Request sales return';
    if (props.mode === 'unlinked') return 'Return without a bill';

    return 'New sales return';
});

const submitLabel = computed(() => (props.mode === 'request' ? 'Submit for approval' : 'Post sales return'));
const processingLabel = computed(() => (props.mode === 'request' ? 'Submitting...' : 'Posting...'));

const { totalCells, canSubmit, blockedReason } = useSaleReturnCreateGate(props, form, {
    isUnlinked,
    totals,
    payloadLines,
    lineErrors,
    unlinkedTotals,
    unlinkedPayloadLines,
    hasIncompleteLine,
    incompleteLineCount,
    refundSplitError,
});

// The refund panel is open by default (a refund is a main decision on a
// return); when it is folded away its errors surface above the form instead.
const showMoreOptions = ref(true);
const optionsError = computed(
    () =>
        refundSplitError.value ||
        form.errors.refund_account_id ||
        form.errors.refund_cash_amount ||
        form.errors.refund_bank_amount ||
        null,
);

// The unlinked staging row holds a typed-but-not-added item.
const stagingDirty = ref(false);

/** Anything typed that a cancel would throw away (the form's own defaults do not count). */
const hasEntries = computed(
    () =>
        stagingDirty.value ||
        String(form.reason).trim() !== '' ||
        !!form.refund_account_id ||
        hasRefundSplit.value ||
        unlinkedLines.length > 0 ||
        Object.values(quantities).some((value) => String(value ?? '').trim() !== '') ||
        Object.values(bonusQuantities).some((value) => String(value ?? '').trim() !== ''),
);

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    if (hasEntries.value) {
        const discard = await confirm({
            title: 'Discard this return?',
            message: 'The items and details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard return',
            cancelLabel: 'Keep editing',
        });

        if (!discard) {
            return;
        }
    }

    emit('cancel');
}

function submit() {
    if (isUnlinked.value) {
        form
            .transform((data) => withBranch({
                customer_id: data.customer_id,
                date: data.date,
                reason: data.reason || null,
                store_id: data.store_id || null,
                project_id: data.project_id ?? null,
                non_taxable: data.non_taxable === true,
                ...refundPayload(data),
                // The server recomputes and refuses a total that no longer
                // matches what was previewed here (C8).
                expected_total: unlinkedTotals.value.total,
                lines: unlinkedPayloadLines.value.map((line) => ({
                    item_id: line.item_id,
                    item_unit_id: line.item_unit_id,
                    quantity: line.quantity,
                    bonus_quantity: line.bonus_quantity,
                    rate: line.rate,
                })),
            }))
            .post(submitUrl.value, {
                preserveScroll: true,
                onSuccess: () => emit('posted'),
                onError: revealServerError,
            });

        return;
    }

    form
        .transform((data) => ({
            sale_id: props.selectedSale.id,
            date: data.date,
            reason: data.reason || null,
            store_id: data.store_id || null,
            project_id: data.project_id ?? null,
            ...refundPayload(data),
            expected_total: totals.value.total,
            lines: payloadLines.value,
        }))
        .post(submitUrl.value, {
            preserveScroll: true,
            onSuccess: () => emit('posted'),
            onError: revealServerError,
        });
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="text-base font-bold text-text-strong">{{ heading }}</h3>
                <p class="mt-0.5 text-xs text-text-muted">
                    <template v-if="mode === 'request'">Sends the return to an approver. Nothing is posted until it is approved.</template>
                    <template v-else-if="mode === 'unlinked'">For goods returned with no bill from this system. Posts immediately as a credit note.</template>
                    <template v-else>Pick the original bill, then enter how many units came back. Posting adds the stock back and credits the customer.</template>
                    Fields marked * are required.
                </p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">Cancel</Button>
        </div>

        <div ref="bannerEl">
            <p v-if="form.errors.lines" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.lines }}
            </p>
            <p v-if="form.errors.expected_total" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.expected_total }}
            </p>
            <!-- The picked bill was refused: the picker is gone, so say so here. -->
            <p v-if="selectedSale && form.errors.sale_id" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.sale_id }}
            </p>
            <!-- Branch refusal: shown here whenever the picker is not on screen. -->
            <p v-if="!showBranchPicker && form.errors.branch_id" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.branch_id }}
            </p>
            <p v-if="!showMoreOptions && optionsError" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ optionsError }}
            </p>
        </div>

        <form ref="formEl" class="flex flex-1 flex-col gap-4" @submit.prevent="submit">
            <SaleReturnCreateSalePicker
                v-if="!isUnlinked && !selectedSale"
                v-model:search-term="searchTerm"
                :sales="sales"
                :sale-rows="saleRows"
                :searching="searching"
                :error="form.errors.sale_id"
                @search="searchSales"
                @page="goToPage"
                @pick="pickSale"
            />

            <template v-else>
                <SaleReturnCreateHeaderCard
                    v-model:branch-id="branchId"
                    :form="form"
                    :is-unlinked="isUnlinked"
                    :selected-sale="selectedSale"
                    :invoice-settings="invoiceSettings"
                    :customer-options="customerOptions"
                    :store-options="storeOptions"
                    :project-options="projectOptions"
                    :show-project="projectOptions.length > 1"
                    :branch-options="branchOptions"
                    :show-branch-picker="showBranchPicker"
                    @change-sale="clearSale"
                />

                <SaleReturnCreateUnlinkedFields
                    v-if="isUnlinked"
                    :item-options="itemOptions"
                    :unlinked-lines="unlinkedLines"
                    :unlinked-totals="unlinkedTotals"
                    :unit-options-for="unitOptionsFor"
                    :unit-label-for="unitLabelFor"
                    :line-errors="unlinkedLineErrors"
                    @add-line="addUnlinkedLine"
                    @remove-line="removeUnlinkedLine"
                    @item-picked="onUnlinkedItemPicked"
                    @staging-dirty="(dirty) => (stagingDirty = dirty)"
                />

                <Card v-else variant="panel" title="Items" class="!p-4">
                    <SaleReturnCreateLinkedLines
                        :lines="selectedSale.lines"
                        :quantities="quantities"
                        :bonus-quantities="bonusQuantities"
                        :credits="credits"
                        :bonuses="bonuses"
                        :line-errors="linkedLineErrors"
                        @update:quantity="(saleLineId, value) => (quantities[saleLineId] = value)"
                        @update:bonus-quantity="(saleLineId, value) => (bonusQuantities[saleLineId] = value)"
                    />
                </Card>

                <Transition name="extras">
                    <SaleReturnCreateRefundFields
                        v-if="showMoreOptions"
                        :form="form"
                        :refund-account-options="refundAccountOptions"
                        :refund-due="refundDue"
                        :refund-split-error="refundSplitError"
                    />
                </Transition>

                <SaleReturnCreateTotalsBar
                    v-model:show-more-options="showMoreOptions"
                    :cells="totalCells"
                    :can-submit="canSubmit"
                    :processing="form.processing"
                    :submit-label="submitLabel"
                    :processing-label="processingLabel"
                    :blocked-reason="blockedReason"
                    :staging-pending="stagingDirty"
                    @cancel="requestCancel"
                />
            </template>
        </form>
    </div>
</template>

<style scoped>
/* The refund panel pops in/out via v-if; without this it would snap
   instantly and read as a layout jump rather than an intentional toggle. */
.extras-enter-active,
.extras-leave-active {
    transition:
        opacity 150ms ease,
        transform 150ms ease;
}
.extras-enter-from,
.extras-leave-to {
    opacity: 0;
    transform: translateY(-4px);
}
</style>
