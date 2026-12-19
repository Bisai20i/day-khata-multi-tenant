<script setup>
import { ref, computed, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import DismissibleAlert from '@/components/ui/DismissibleAlert.vue';
import SaleCreateCustomerCard from '@/components/sales/SaleCreateCustomerCard.vue';
import SaleCreateCustomerModal from '@/components/sales/SaleCreateCustomerModal.vue';
import SaleCreateItemModal from '@/components/sales/SaleCreateItemModal.vue';
import SaleCreateStagingRow from '@/components/sales/SaleCreateStagingRow.vue';
import SaleCreateLinesTable from '@/components/sales/SaleCreateLinesTable.vue';
import SaleCreatePaymentNotes from '@/components/sales/SaleCreatePaymentNotes.vue';
import SaleCreateMoreOptions from '@/components/sales/SaleCreateMoreOptions.vue';
import SaleCreateExportToggle from '@/components/sales/SaleCreateExportToggle.vue';
import SaleCreateTotalsBar from '@/components/sales/SaleCreateTotalsBar.vue';
import SaleCorrectionReason from '@/components/sales/SaleCorrectionReason.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useSaleCreateItems } from '@/composables/useSaleCreateItems';
import { useSaleCreatePreview } from '@/composables/useSaleCreatePreview';
import { useSaleCreateCustomer } from '@/composables/useSaleCreateCustomer';
import { compareMoney, percentOf } from '@/lib/money';
import { toSaleCreatePayload } from '@/lib/saleCreate';
import { normalizeRoundOff } from '@/lib/roundOff';
import { todayInKathmandu } from '@/lib/format';
import { getRememberedInvoiceType, rememberInvoiceType } from '@/lib/invoiceTypePreference';
import { usePermissions } from '@/composables/usePermissions';
import PosEstimateModal from '@/components/pos/PosEstimateModal.vue';
import { useSaleEstimate } from '@/composables/useSaleEstimate';
import { useToast } from '@/composables/useToast';
import Badge from '@/components/ui/Badge.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { useDocumentBranchStore } from '@/composables/useDocumentBranchStore';
import { useAddAnotherPreference } from '@/composables/useAddAnotherPreference';
import { saleEditFormData, customersForEditedSale, missingEditedItemIds } from '@/composables/useSaleEditPrefill';
import { advanceFocusOnEnter } from '@/lib/formEnter';
import { useSalesEntryLabels, useNepaliEntryTypography } from '@/composables/useSalesEntryLabels';

/**
 * Every rupee shown on this form comes from calculateDocument(), the exact
 * mirror of the server's App\Support\Billing\DocumentCalculator (CONTRACTS
 * C3/C8). Nothing here adds up a bill on its own: the audit found the preview
 * quoting 56.49 for a bill the server stored as 56.50 (P0-8), because the
 * browser summed unrounded floats and rounded halves the other way.
 *
 * The preview's total is submitted as `expected_total`; if the server arrives
 * at anything else it refuses the save rather than booking a different amount
 * than the one on screen.
 */
const props = defineProps({
    customers: { type: Array, default: () => [] },
    areas: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    itemCategories: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    tdsAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    agents: { type: Array, default: () => [] },
    // Active projects (cost centres): { id, code, name }. Optional; the
    // chosen one tags every line of the sale's voucher.
    projects: { type: Array, default: () => [] },
    // Saved boilerplate lines a cashier can drop into Narration
    // (audit section 4 polish, "note templates") - see SaleController
    // ::storeNoteTemplate()/destroyNoteTemplate().
    noteTemplates: { type: Array, default: () => [] },
    // The tenant's protected walk-in customer (audit section 3 "Sales") -
    // preselected below so a counter sale with nobody to name still has a
    // valid customer_id without the cashier hunting for it.
    walkInCustomerId: { type: Number, default: null },
    invoiceSettings: {
        type: Object,
        default: () => ({
            default_vat_rate: '13.00',
            default_store_id: null,
            active_invoice_type: 'full',
            round_off_enabled: false,
            round_off_precision: '1',
        }),
    },
    // Branch picker (BranchFormOptions::props()); empty unless the company
    // runs several branches.
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Edit mode: the stored bill to amend (SaleController::editingSalePayload()).
    // Fixed for the life of this component - the parent keys it by bill id.
    editing: { type: Object, default: null },
});

const emit = defineEmits(['cancel', 'posted']);
const { confirm } = useConfirm();
const page = usePage();
const { can } = usePermissions();
const t = useSalesEntryLabels();
useNepaliEntryTypography();

// An issued bill keeps its invoice type and branch; both stay read-only here.
const isEditing = props.editing !== null;
// A printed (IRD-issued) invoice cannot be edited: saving cancels it with a
// credit note and issues a replacement under a new number, dated today
// (POST /sales/{id}/correct). Everything else about the form is an edit's.
const isCorrecting = isEditing && props.editing.correcting === true;
const CORRECTION_REASON_MIN = 10;
const customerChoices = computed(() => customersForEditedSale(props.customers, props.editing));
const missingItemCount = computed(() => missingEditedItemIds(props.items, props.editing).length);

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    // An edited bill always has lines; only a changed field is something to lose.
    const hasEntries = form.isDirty || (!isEditing && form.lines.length > 0);
    if (hasEntries) {
        const discard = await confirm({
            title: t(isEditing ? 'Discard your changes?' : 'Discard this sale?'),
            message: t(
                isEditing
                    ? 'The changes you made to this sale have not been saved and will be lost.'
                    : 'The items and details you entered have not been saved and will be lost.',
            ),
            tone: 'danger',
            confirmLabel: t(isEditing ? 'Discard changes' : 'Discard sale'),
            cancelLabel: t('Keep editing'),
        });
        if (!discard) return;
    }
    emit('cancel');
}

// The company-wide type 'both' (ABIT + Full Tax) is a choice made per sale, so
// the form itself only ever carries 'full', 'abbreviated' or 'pan' - never 'both'.
function defaultInvoiceType() {
    const type = props.invoiceSettings?.active_invoice_type ?? 'full';
    return type === 'both' ? 'full' : type;
}

// Where a customer the cashier may toggle for starts: the type they last
// picked by hand, else the company default - so the next bill doesn't snap
// back to Full Tax after they chose ABIT.
function preferredInvoiceType() {
    return getRememberedInvoiceType() ?? defaultInvoiceType();
}

function defaultFormData() {
    if (isEditing) {
        const editData = { ...saleEditFormData(props.editing), is_export: props.editing.is_export === true };

        // The replacement is always dated today (the server forces it too).
        return isCorrecting ? { ...editData, date: todayInKathmandu(), reason: '' } : editData;
    }

    const walkInCustomer = props.customers.find((c) => c.id === props.walkInCustomerId) ?? null;

    return {
        // Defaults to the walk-in customer (audit section 3 "Sales") - still
        // freely changeable, this just saves the cashier a click on the
        // common case of a counter sale nobody bothers to name.
        customer_id: props.walkInCustomerId ?? null,
        invoice_type: invoiceTypeTogglable(walkInCustomer) ? preferredInvoiceType() : defaultInvoiceType(),
        store_id: props.invoiceSettings.default_store_id ?? null,
        is_export: false,
        chalani_number: '',
        // Asia/Kathmandu, not UTC: between midnight and 05:45 local time a
        // toISOString() default dated the bill to the previous day.
        date: todayInKathmandu(),
        payment_mode: 'cash',
        bank_account_id: null,
        discount: '',
        discount_type: 'flat',
        round_off: '',
        cash_amount: '',
        bank_amount: '',
        tds_account_id: null,
        tds_amount: '',
        agent_id: null,
        commission_amount: '',
        project_id: null,
        narration: '',
        // Items only ever enter the bill through the "Add item" staging
        // panel (SaleCreateStagingRow) - no starter blank row here.
        lines: [],
    };
}

const form = useForm(defaultFormData());

// The replacement invoice's date is not the cashier's to choose: if the date
// picker moves it, it snaps straight back to today.
if (isCorrecting) {
    watch(
        () => form.date,
        (date) => {
            if (date !== todayInKathmandu()) form.date = todayInKathmandu();
        },
    );
}

const correctionReasonMissing = computed(() => isCorrecting && (form.reason ?? '').trim().length < CORRECTION_REASON_MIN);

const selectedCustomer = computed(() => props.customers.find((c) => c.id === form.customer_id) ?? null);
// The cashier may pick Full Tax / ABIT per sale when the customer accepts
// both, or - for a customer with no restriction - when the company type is
// 'both'. A customer locked to one mode (and a PAN company) never toggles.
function invoiceTypeTogglable(customer) {
    const companyType = props.invoiceSettings?.active_invoice_type;
    if (companyType === 'pan') return false;
    const mode = customer?.invoicing_mode ?? null;
    return mode === 'both' || (companyType === 'both' && mode !== 'full' && mode !== 'abbreviated');
}

const canToggleInvoiceType = computed(() => !isEditing && invoiceTypeTogglable(selectedCustomer.value));

// True while form.invoice_type was set by the customer (a fixed mode, or no
// choice allowed so the company default) rather than picked by the cashier, so
// it is not carried over as a "choice".
let invoiceTypeImposedByCustomer = false;

function syncInvoiceType(customer) {
    // An issued bill's type is locked: neither the customer nor the stored
    // "last picked" preference may change it.
    if (isEditing) return;
    if (props.invoiceSettings?.active_invoice_type === 'pan') {
        form.invoice_type = 'pan';
        return;
    }
    const mode = customer?.invoicing_mode ?? null;
    if (mode === 'full' || mode === 'abbreviated') {
        form.invoice_type = mode;
        invoiceTypeImposedByCustomer = true;
    } else if (invoiceTypeTogglable(customer)) {
        const isChoice = form.invoice_type === 'full' || form.invoice_type === 'abbreviated';
        if (!isChoice || invoiceTypeImposedByCustomer) {
            form.invoice_type = preferredInvoiceType();
        }
        invoiceTypeImposedByCustomer = false;
    } else {
        form.invoice_type = defaultInvoiceType();
        invoiceTypeImposedByCustomer = true;
    }
}

watch(selectedCustomer, syncInvoiceType, { immediate: true });

// Export (zero-rated) is a Full Tax-only option: leaving that type clears it.
watch(
    () => form.invoice_type,
    (type) => {
        if (type !== 'full') form.is_export = false;
    },
);
const isExport = computed(() => form.is_export === true && form.invoice_type === 'full');

// The cashier's own Full Tax / ABIT click: applied and remembered for the next bill.
function chooseInvoiceType(type) {
    if (isEditing) return;
    form.invoice_type = type;
    rememberInvoiceType(type);
}

const invoiceType = computed(() => form.invoice_type || defaultInvoiceType());

const invoiceTypeDetails = computed(() => {
    switch (invoiceType.value) {
        case 'pan':
            return {
                label: t('PAN Invoice'),
                badgeVariant: 'neutral',
                description: t('Non-VAT PAN invoice (0.00% Tax)'),
            };
        case 'abbreviated':
            return {
                label: t('ABIT Bill'),
                badgeVariant: 'warning',
                description: t('IRD Abbreviated Bill (Max NPR 10,000.00 ceiling)'),
            };
        case 'full':
        default:
            return {
                label: t('VAT Invoice ({rate}%)', { rate: props.invoiceSettings?.default_vat_rate ?? '13' }),
                badgeVariant: 'info',
                description: t('Standard VAT invoice ({rate}% Tax)', { rate: props.invoiceSettings?.default_vat_rate ?? '13' }),
            };
    }
});

const projectOptions = computed(() => [
    { value: null, label: t('No project') },
    ...props.projects.map((project) => ({ value: project.id, label: project.code ? `${project.code} - ${project.name}` : project.name })),
]);

const roundOffEnabled = computed(() => !!props.invoiceSettings.round_off_enabled);

// Branch of the bill (plan 12, BR12): hidden, and left out of the payload,
// unless the company runs several branches and the user may pick. The store
// follows the branch.
const { branchId, showPicker, withBranch, storeChoices } = useDocumentBranchStore({
    branchOptions: () => props.branchOptions,
    defaultBranchId: () => props.defaultBranchId,
    stores: () => props.stores,
    getStoreId: () => form.store_id,
    setStoreId: (id) => {
        form.store_id = id;
    },
    preferredStoreId: () => props.invoiceSettings.default_store_id,
});

// An edited bill stays in its own branch. The hook above may already have
// moved the store to the default branch's, so the bill's own store (which may
// still change, within this branch) is put back before the defaults are taken.
if (isEditing) {
    branchId.value = props.editing.branch_id ?? branchId.value;
    form.store_id = props.editing.store_id ?? null;
}
const editedBranchName = isEditing ? (props.branchOptions.find((option) => option.id === props.editing.branch_id)?.name ?? null) : null;

// A store the branch picked for a fresh form is not something the user
// typed, so it must not make Cancel ask about unsaved changes.
form.defaults('store_id', form.store_id);

// The create payload, with Round Off always '' while the tenant has the
// feature off so a stale value can never be submitted or estimated.
function buildPayload(data) {
    return { ...toSaleCreatePayload(data), round_off: roundOffEnabled.value ? normalizeRoundOff(data.round_off) : '' };
}

const { isPanInvoice, effectiveVatRate, itemOptions, itemsById, selectLineUnit, selectLineItem, applyLineMrp } =
    useSaleCreateItems(props, computed(() => form.invoice_type), isExport);

const { totals, totalBeforeRoundOff, previewError, toggleHeaderDiscountType, showBankField, showPartialFields, partialBalanced, canSubmit } =
    useSaleCreatePreview(form, { itemsById, isPanInvoice, effectiveVatRate, roundOffEnabled, isExport });
const isAbitOverCeiling = computed(() => {
    return form.invoice_type === 'abbreviated' && totals.value && compareMoney(totals.value.total, '10000.00') > 0;
});
const stagingRow = ref(null);
const {
    customerModalOpen,
    customerForm,
    openCustomerModal,
    closeCustomerModal,
    submitCustomer,
    itemModalOpen,
    itemForm,
    itemCategoryOptions,
    openItemModal,
    closeItemModal,
    submitItem,
} = useSaleCreateCustomer(form, props, {
    stageItem: (itemId) => stagingRow.value?.stage(itemId),
});

// Estimate: the bill this form would post, previewed without saving. Sent
// to the sales-gated twin of the POS route, since this page needs no pos.view.
const { estimateOpen, estimateUrl, estimateHtml, estimateLoading, openEstimate, closeEstimate } = useSaleEstimate({
    form,
    totals,
    previewError,
    toast: useToast().toast,
    url: '/sales/estimate',
    buildPayload: () => buildPayload(form.data()),
});

// Progressive disclosure for the remaining rare fields (Store, header
// discount, TDS, agent) - Narration stays directly visible per the redesign,
// it's common enough not to hide.
const showMoreOptions = ref(false);
const showLineExtras = ref(false);

function selectAgent(agentId) {
    form.agent_id = agentId;

    if (!agentId) {
        form.commission_amount = '';
        return;
    }

    const agent = props.agents.find((a) => a.id === agentId);
    if (agent?.commission_rate && totals.value) {
        form.commission_amount = percentOf(totals.value.total, String(agent.commission_rate));
    }
}

// "Add another": keep this form open after a save, blank and ready for the
// next bill, instead of closing it back to the list. Remembered per browser.
const addAnother = useAddAnotherPreference('daykhata.sale.addAnother');

/**
 * A fresh bill: the defaults a newly opened form has, apart from the branch
 * and store, which stay as chosen (the branch picker is not reset, so the
 * store must keep matching it). Setting the defaults first stops Inertia
 * taking the just-posted bill as the new "unchanged" state.
 */
function resetForNextSale() {
    form.defaults({ ...defaultFormData(), store_id: form.store_id });
    form.reset();
    form.clearErrors();
    syncInvoiceType(selectedCustomer.value);
    stagingRow.value?.reset();
    stagingRow.value?.focusItem();
}

function submit(print = false, copies = 1) {
    if (!totals.value) return;
    // Server enforces 10-500 characters; this just spares the round trip.
    if (correctionReasonMissing.value) return;

    const expectedTotal = totals.value.total;

    const request = form.transform((data) =>
        withBranch({
            ...buildPayload(data),
            expected_total: expectedTotal,
            ...(isCorrecting ? { date: todayInKathmandu(), reason: data.reason.trim() } : {}),
        }),
    );
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            // C11: the server flashes exactly which document it just created,
            // so this opens that bill's print view instead of guessing the
            // newest id out of the list it was redirected to.
            const created = page.props.flash?.created;
            if (print && created?.print_url && can('sales.print')) {
                window.open(`${created.print_url}?copies=${copies}`, '_blank');
            }
            // An edit has no "next bill": it always closes back to the list.
            if (addAnother.value && !isEditing) {
                resetForNextSale();
                return;
            }
            emit('posted');
        },
    };

    if (isCorrecting) {
        // The flashed `created` is the REPLACEMENT invoice, so Save & Print
        // above prints that one, not the cancelled original.
        request.post(`/sales/${props.editing.id}/correct`, options);
    } else if (isEditing) {
        request.put(`/sales/${props.editing.id}`, options);
    } else {
        request.post('/sales', options);
    }
}
</script>

<template>
    <div class="flex flex-1 flex-col">
    <div class="mb-4 flex items-center justify-between">
        <div>
            <h3 class="text-base font-bold text-text-strong">
                {{
                    isCorrecting
                        ? t('Correct invoice {number}', { number: editing.invoice_number })
                        : isEditing
                          ? t('Edit sale {number}', { number: editing.invoice_number })
                          : t('New sale')
                }}
            </h3>
            <p v-if="isCorrecting" class="text-xs text-text-muted">
                {{ t('This invoice has been printed and issued. It cannot be edited. Saving will cancel it with a credit note and issue a new replacement invoice under a new number, dated today.') }}
            </p>
            <p v-else class="text-xs text-text-muted">
                <template v-if="isEditing">
                    {{ t('Saving reverses the posted entries and reposts them under the same invoice number. The invoice type and branch cannot be changed.') }}
                </template>
                <template v-else>{{ t('Fields marked * are required. Totals update as you add items.') }}</template>
            </p>
        </div>
        <div class="flex items-center gap-3">
            <div
                v-if="canToggleInvoiceType"
                class="inline-flex items-center border-[1.5px] border-border bg-bg-subtle p-0.5 text-xs"
                role="group"
                :aria-label="t('Invoice type')"
            >
                <button
                    type="button"
                    :class="[
                        'px-2.5 py-1 font-semibold transition-colors',
                        invoiceType === 'full'
                            ? 'bg-primary text-white'
                            : 'text-text-muted hover:text-text-strong',
                    ]"
                    @click="chooseInvoiceType('full')"
                >
                    {{ t('Full Tax') }}
                </button>
                <button
                    type="button"
                    :class="[
                        'px-2.5 py-1 font-semibold transition-colors',
                        invoiceType === 'abbreviated'
                            ? 'bg-amber-500 text-white'
                            : 'text-text-muted hover:text-text-strong',
                    ]"
                    @click="chooseInvoiceType('abbreviated')"
                >
                    {{ t('ABIT') }}
                </button>
            </div>
            <Badge
                v-else
                pill
                :variant="invoiceTypeDetails.badgeVariant"
                :title="isEditing ? t('An issued bill keeps its invoice type.') : invoiceTypeDetails.description"
            >
                {{ invoiceTypeDetails.label }}
            </Badge>
            <Badge v-if="isEditing && editedBranchName" pill variant="neutral" :title="t('An issued bill keeps its branch.')">
                {{ t('Branch') }}: {{ editedBranchName }}
            </Badge>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">{{ t('Cancel') }}</Button>
        </div>
    </div>

    <p v-if="missingItemCount > 0" class="mb-4 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-sm text-warning-text" role="alert">
        {{ missingItemCount }} {{ t(missingItemCount === 1 ? 'line uses an item' : 'lines use items') }} {{ t('that no longer exist.') }}
        {{ t('Its figures cannot be previewed here; remove the line or the save may be refused.') }}
    </p>
    <p v-if="form.errors.lines || form.errors.edit_count" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger">
        {{ form.errors.lines || form.errors.edit_count }}
    </p>
    <p v-if="form.errors.expected_total" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger">
        {{ form.errors.expected_total }}
    </p>
    <!-- Branch and store refusals: shown here whenever their own field is
         not on screen (picker hidden, More options closed). -->
    <p v-if="form.errors.branch_id" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
        {{ form.errors.branch_id }}
    </p>
    <p v-if="!showMoreOptions && form.errors.store_id" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
        {{ form.errors.store_id }}
    </p>

    <form class="flex flex-1 flex-col gap-4" @submit.prevent="submit(false)" @keydown.enter="advanceFocusOnEnter">
        <div v-if="isAbitOverCeiling" class="border-[1.5px] border-danger bg-danger-bg px-4 py-3 text-sm text-danger">
            <strong>{{ t('ABIT Bill Exceeds Statutory Limit:') }}</strong> {{ t('Abbreviated tax invoices cannot exceed NPR 10,000.00 under IRD Rule 18. Current total is NPR {total}. Please reduce quantities before posting.', { total: totals?.total ?? '' }) }}
        </div>

        <SaleCreateCustomerCard :form="form" :customers="customerChoices" :date-locked="isCorrecting" @add-customer="openCustomerModal" />

        <SaleCreateExportToggle v-if="form.invoice_type === 'full'" v-model="form.is_export" :error="form.errors.is_export" />

        <!-- Items: staging row + the bill's committed lines, merged into
             one section instead of two separate cards. -->
        <Card variant="panel" class="!p-4">
            <template #title>
                <div class="flex items-center justify-between">
                    <span>{{ t('Items') }}</span>
                    <button type="button" class="text-xs font-semibold tracking-normal text-primary normal-case" @click="showLineExtras = !showLineExtras">
                        {{ t(showLineExtras ? 'Hide bonus & MRP columns' : 'Show bonus & MRP columns') }}
                    </button>
                </div>
            </template>

            <SaleCreateStagingRow
                ref="stagingRow"
                :tr="t"
                :item-options="itemOptions"
                :items-by-id="itemsById"
                :show-line-extras="showLineExtras"
                :select-item="selectLineItem"
                :select-unit="selectLineUnit"
                :apply-mrp="applyLineMrp"
                @add="(line) => form.lines.push(line)"
                @add-item="openItemModal"
            />

            <SaleCreateLinesTable
                :tr="t"
                :lines="form.lines"
                :errors="form.errors"
                :item-options="itemOptions"
                :items-by-id="itemsById"
                :show-line-extras="showLineExtras"
                :effective-vat-rate="isExport ? '0.00' : effectiveVatRate"
                :totals="totals"
                :select-item="selectLineItem"
                :select-unit="selectLineUnit"
                :apply-mrp="applyLineMrp"
                @remove="(index) => form.lines.splice(index, 1)"
            />

            <DismissibleAlert :message="previewError" />
        </Card>

        <SaleCreatePaymentNotes
            :form="form"
            :bank-accounts="bankAccounts"
            :note-templates="noteTemplates"
            :show-bank-field="showBankField"
            :show-partial-fields="showPartialFields"
        />

        <SaleCorrectionReason v-if="isCorrecting" v-model="form.reason" :error="form.errors.reason" :min-length="CORRECTION_REASON_MIN" />

        <div v-if="projects.length > 0" class="grid grid-cols-1 gap-4 md:grid-cols-3">
            <div>
                <Label for="sale-project" class="mb-1">{{ t('Project') }}</Label>
                <Combobox
                    id="sale-project"
                    :model-value="form.project_id"
                    :options="projectOptions"
                    :placeholder="t('No project')"
                    @update:model-value="(v) => (form.project_id = v)"
                />
                <p v-if="form.errors.project_id" class="mt-1 text-sm text-danger">{{ form.errors.project_id }}</p>
            </div>
        </div>

        <!-- Toggled from the sticky bar below (left side, chevron
             indicator) - the panel itself still renders here, directly
             above the totals, so it never fights the floating bar for
             space. -->
        <Transition name="extras">
            <SaleCreateMoreOptions
                v-if="showMoreOptions"
                :form="form"
                :stores="storeChoices"
                :tds-accounts="tdsAccounts"
                :agents="agents"
                @toggle-discount-type="toggleHeaderDiscountType"
                @select-agent="selectAgent"
            />
        </Transition>

        <SaleCreateTotalsBar
            :tr="t"
            v-model:show-more-options="showMoreOptions"
            v-model:round-off="form.round_off"
            v-model:add-another="addAnother"
            :show-add-another="!isEditing"
            :submit-label="t(isCorrecting ? 'Issue credit note & replacement' : isEditing ? 'Update sale' : 'Save & post sale')"
            :processing-label="t(isCorrecting ? 'Issuing...' : isEditing ? 'Saving...' : 'Posting...')"
            :cannot-submit-hint="
                t(
                    isCorrecting
                        ? 'Enter a reason of at least 10 characters, choose a customer and add at least one item to save.'
                        : 'Choose a customer and date and add at least one item to save.',
                )
            "
            :totals="totals"
            :round-off-enabled="roundOffEnabled"
            :round-off-precision="String(invoiceSettings.round_off_precision ?? '1')"
            :total-before-round-off="totalBeforeRoundOff"
            :round-off-error="form.errors.round_off"
            :show-partial-fields="showPartialFields"
            :partial-balanced="partialBalanced"
            :can-submit="canSubmit && !isAbitOverCeiling && !correctionReasonMissing"
            :is-pan="form.invoice_type === 'pan'"
            :processing="form.processing"
            :can-estimate="form.lines.length > 0 && !isAbitOverCeiling"
            @cancel="requestCancel"
            @estimate="openEstimate"
            @print="(copies) => submit(true, copies)"
        />
    </form>

    <SaleCreateCustomerModal
        :open="customerModalOpen"
        :customer-form="customerForm"
        :areas="areas"
        @close="closeCustomerModal"
        @submit="submitCustomer"
    />

    <SaleCreateItemModal
        :open="itemModalOpen"
        :item-form="itemForm"
        :item-category-options="itemCategoryOptions"
        @close="closeItemModal"
        @submit="submitItem"
    />

    <PosEstimateModal :open="estimateOpen" :url="estimateUrl" :html="estimateHtml" :loading="estimateLoading" @close="closeEstimate" />
    </div>
</template>

<style scoped>
/* The More-options panel pops in/out via v-if; without this it would snap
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
