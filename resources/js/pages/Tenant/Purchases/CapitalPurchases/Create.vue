<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import DismissibleAlert from '@/components/ui/DismissibleAlert.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';
import CapitalPurchaseCreateHeaderCard from '@/components/purchases/CapitalPurchaseCreateHeaderCard.vue';
import CapitalPurchaseCreateLines from '@/components/purchases/CapitalPurchaseCreateLines.vue';
import CapitalPurchaseCreateMoreOptions from '@/components/purchases/CapitalPurchaseCreateMoreOptions.vue';
import SupplierQuickAddModal from '@/components/purchases/SupplierQuickAddModal.vue';
import SaleCreateTotalsBar from '@/components/sales/SaleCreateTotalsBar.vue';
import { addMoney, calculateDocument, moneyEquals, parseMoney } from '@/lib/money';
import { todayInKathmandu } from '@/lib/format';
import { normalizeRoundOff, roundOffLimitError, totalBeforeRoundOff as totalBeforeRoundOffOf } from '@/lib/roundOff';
import { useBranchField } from '@/composables/useBranchField';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';

/**
 * Laid out like Purchases/Create.vue: one header card, the bill's lines, a
 * Payment | Notes row, rare fields behind "More options" and the sticky totals
 * bar (SaleCreateTotalsBar, as Quotations/Create.vue reuses it). A capital /
 * service bill has no items or stock, so the lines are account + amount rows
 * (CapitalPurchaseCreateLines) rather than the item staging row. Every rupee
 * shown comes from calculateDocument(); its total is submitted as
 * `expected_total`.
 */

const props = defineProps({
    suppliers: { type: Array, default: () => [] },
    // Areas for the quick-add supplier's optional Area field (Area::options()).
    areas: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    defaultVatRate: { type: String, default: '13.00' },
    // Round Off box: only while the tenant has the feature switched on
    // (Settings > Round off); the step is the tenant's chosen precision.
    roundOffEnabled: { type: Boolean, default: false },
    roundOffPrecision: { type: String, default: '1' },
    depreciationCategories: { type: Array, default: () => [] },
    depreciationMethods: { type: Array, default: () => [] },
    // Branch picker (BranchFormOptions::props() on the server, plan 12).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Projects ({ id, code, name }) the bill may be tagged with; empty hides the picker.
    projects: { type: Array, default: () => [] },
});

const emit = defineEmits(['cancel', 'posted']);
const { confirm } = useConfirm();

// Branches (plan 12, BR12): a multi-branch company picks the bill's branch and
// the store list follows it; a tracked asset gets the bill's branch on the
// server. Everyone else submits exactly what they did before (withBranch()).
const { branchId, branchOptions, showPicker, withBranch, storesForBranch, keepStoreInBranch } = useBranchField(
    () => props.branchOptions,
    () => props.defaultBranchId,
);

// "+" beside the supplier picker (Capital and Service bills alike): POST
// /suppliers is gated suppliers.create. The new supplier is selected for the
// bill once the reloaded `suppliers` prop holds it (SupplierQuickAddModal).
const { can } = usePermissions();
const canAddSupplier = computed(() => can('suppliers.create'));
const supplierModalOpen = ref(false);

function selectCreatedSupplier(supplierId) {
    form.supplier_id = supplierId;
}

const supplierOptions = computed(() => props.suppliers.map((s) => ({
    value: s.id,
    label: s.name,
    meta: s.is_combined ? 'Both' : undefined,
    metaClass: s.is_combined ? 'text-primary' : undefined,
})));
const storeOptions = computed(() => storesForBranch(props.stores).map((s) => ({ value: s.id, label: s.name })));
const accountOptions = computed(() =>
    props.accounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);
const bankAccountOptions = computed(() =>
    props.bankAccounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);

// reka-ui's Select cannot hold an empty value, so "no project" is a
// sentinel option, stored back as null.
const NO_PROJECT = 'none';
const projectOptions = computed(() => [
    { value: NO_PROJECT, label: 'No project' },
    ...props.projects.map((project) => ({
        value: project.id,
        label: project.code ? `${project.code} - ${project.name}` : project.name,
    })),
]);

const typeOptions = [
    { value: 'capital', label: 'Capital' },
    { value: 'service', label: 'Service' },
];

const paymentModeOptions = [
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
    { value: 'partial', label: 'Partial (Cash + Bank)' },
    { value: 'credit', label: 'Credit' },
];

const depreciationCategoryOptions = computed(() => props.depreciationCategories.map((c) => ({ value: c, label: c })));
const depreciationMethodOptions = computed(() => props.depreciationMethods.map((m) => ({ value: m, label: m.toUpperCase() })));

function emptyLine() {
    return {
        account_id: null,
        amount: '',
        narration: '',
        vatable: true,
        // Asset register (item 5): opt-in per line, capital purchases only.
        create_asset: false,
        asset_name: '',
        depreciation_category: null,
        depreciation_method: null,
        depreciation_rate: '',
        salvage_value: '',
    };
}

// The company rate or none: the server refuses any other figure (flags G-03).
const vatRateOptions = computed(() => [
    { value: props.defaultVatRate, label: `${formatRateLabel(props.defaultVatRate)}% (company rate)` },
    { value: '0.00', label: '0% (no VAT)' },
]);

function formatRateLabel(rate) {
    // Trailing zeros only after a decimal point, so "13.00" -> "13" but "100" stays "100".
    return String(rate).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

const form = useForm({
    supplier_id: null,
    supplier_pan: '',
    store_id: null,
    type: 'capital',
    bill_number: '',
    date: todayInKathmandu(),
    narration: '',
    payment_mode: 'cash',
    bank_account_id: null,
    cash_amount: '',
    bank_amount: '',
    // Bill-level discount, taken off the lines' subtotal before VAT (as on a
    // regular purchase): a rupee amount ('flat') or a percent ('percentage').
    discount: '',
    discount_type: 'flat',
    vat_rate: props.defaultVatRate,
    // Signed Round Off (+ adds to the bill, - reduces it); blank means none.
    round_off: '',
    // Optional project; every line of the bill's voucher is tagged with it.
    project_id: null,
    lines: [emptyLine()],
});

// Another branch clears a store that is not one of its stores back to blank
// ("Default store": the server takes the branch's default store).
keepStoreInBranch(
    () => props.stores,
    () => form.store_id,
    (storeId) => {
        form.store_id = storeId;
    },
    () => null,
);

// The PAN claimed against is snapshotted on the purchase, so it is prefilled
// from the supplier and stays editable for the case where the bill carries a
// different one.
watch(
    () => form.supplier_id,
    (supplierId) => {
        const supplier = props.suppliers.find((s) => s.id === supplierId);
        form.supplier_pan = supplier?.tpin ?? '';
    },
);

function addLine() {
    form.lines.push(emptyLine());
}

function removeLine(index) {
    form.lines.splice(index, 1);
}

// Progressive disclosure for the rare fields (store, supplier PAN, bill discount, VAT rate).
const showMoreOptions = ref(false);
const MORE_OPTIONS_FIELDS = ['store_id', 'supplier_pan', 'discount', 'discount_type', 'vat_rate'];

// A server error on a field that lives behind "More options" would otherwise
// be invisible, so the panel opens itself to show it.
watch(
    () => form.errors,
    (errors) => {
        if (MORE_OPTIONS_FIELDS.some((field) => errors[field])) showMoreOptions.value = true;
    },
);

// Page-level server refusals sit above the form while the Post button is in
// the sticky bar at the bottom, so after a failed post the first refusal is
// scrolled to: the banner, else the More options panel (store, PAN, VAT rate),
// else the first visible alert anywhere on the form (a header field, a line on
// an off-screen row, a payment field).
const pageRoot = ref(null);
const bannerRef = ref(null);
const moreOptionsPanel = ref(null);
const hasBanner = computed(
    () => !!(form.errors.lines || form.errors.expected_total || (form.errors.branch_id && !showPicker.value)),
);

async function scrollToServerError() {
    await nextTick();

    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const hasMoreOptionsError = MORE_OPTIONS_FIELDS.some((field) => form.errors[field]);

    const target =
        bannerRef.value ??
        (hasMoreOptionsError ? moreOptionsPanel.value?.$el : null) ??
        Array.from(pageRoot.value?.querySelectorAll('[role="alert"]') ?? []).find((el) => el.getClientRects().length > 0);

    target?.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
}

watch(
    () => form.errors,
    (errors) => {
        if (Object.keys(errors).length > 0) scrollToServerError();
    },
);

/**
 * Enter in a text field (a supplier / account combobox with nothing
 * highlighted, the date, an amount, a narration) or a checkbox (Taxable,
 * Register as a fixed asset) must not post the whole purchase. A combobox with
 * a highlighted option handles and stops Enter itself (reka-ui's Listbox), so
 * picking with Enter still works; buttons and selects are not guarded.
 */
function blockEnterSubmit(event) {
    if (event.target instanceof HTMLInputElement) event.preventDefault();
}

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    if (form.isDirty) {
        const discard = await confirm({
            title: 'Discard this purchase?',
            message: 'The details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard purchase',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;
    }
    emit('cancel');
}

/** Blank means "nothing entered yet", which the calculator reads as zero. */
function orZero(value) {
    return value === '' || value === null || value === undefined ? '0' : String(value);
}

// A capital purchase has no items and no units, so every line is quantity 1 at
// a rate of the line amount - the same shape the server hands
// DocumentCalculator. Input VAT is computed from the vatable lines and the
// rate; it used to be a number the user typed with nothing tying it to the
// lines (audit P0-20).
const calculated = computed(() =>
    calculateDocument(
        form.lines.map((line) => ({
            quantity: '1',
            rate: orZero(line.amount),
            discount: '0',
            discount_type: 'flat',
            vatable: line.vatable === true,
            conversion_factor: '1',
        })),
        {
            vat_rate: orZero(form.vat_rate),
            discount: orZero(form.discount),
            discount_type: form.discount_type,
            // Ignored (blank) while the tenant has the feature off, matching
            // the server which forces 0.
            round_off: props.roundOffEnabled ? normalizeRoundOff(form.round_off) : '',
        },
    ),
);

// Over the server's +-limit: no total, so it cannot be submitted and the
// message shows instead of a 422 after the click.
const roundOffError = computed(() => (props.roundOffEnabled ? roundOffLimitError(form.round_off) : null));
const preview = computed(() =>
    roundOffError.value ? { ok: false, reason: 'round_off_limit', message: roundOffError.value } : calculated.value,
);

const totals = computed(() => (preview.value.ok ? preview.value.totals : null));

// The bill total with Round Off taken back out - what the "Suggested" chip rounds.
const totalBeforeRoundOff = computed(() =>
    totals.value ? totalBeforeRoundOffOf(totals.value.total, props.roundOffEnabled ? form.round_off : '') : null,
);

// %/Rs toggle, as on a regular purchase. Percentage to flat keeps the exact
// rupee amount the calculator already worked out, so nothing is recomputed in
// the browser; flat to percentage starts the percent box empty.
function toggleHeaderDiscountType() {
    if (form.discount_type === 'percentage') {
        form.discount = totals.value ? totals.value.header_discount : '';
        form.discount_type = 'flat';
    } else {
        form.discount = '';
        form.discount_type = 'percentage';
    }
}

const hasLineInput = computed(() => form.lines.some((line) => line.amount !== ''));

const previewError = computed(
    () => roundOffError.value ?? (!preview.value.ok && hasLineInput.value ? preview.value.message : null),
);

const showBankAccount = computed(() => form.payment_mode === 'bank' || form.payment_mode === 'partial');
const showPartialSplit = computed(() => form.payment_mode === 'partial');
const supplierRequired = computed(() => form.payment_mode === 'credit' || form.payment_mode === 'partial');

// Exact to the paisa, no tolerance: the server refuses anything else, and the
// old 0.01 tolerance left the difference sitting on the supplier's ledger
// forever (audit P0-4).
const splitIsExact = computed(() => {
    if (!showPartialSplit.value || !totals.value) return true;

    const cash = parseMoney(orZero(form.cash_amount));
    const bank = parseMoney(orZero(form.bank_amount));
    if (!cash.ok || !bank.ok) return false;

    return moneyEquals(addMoney(cash.value, bank.value), totals.value.total);
});

const canSubmit = computed(
    () =>
        preview.value.ok &&
        !!form.date &&
        splitIsExact.value &&
        (!supplierRequired.value || !!form.supplier_id) &&
        (!showBankAccount.value || !!form.bank_account_id) &&
        !form.processing,
);

function submit() {
    // withBranch(): branch_id only when the picker shows (plan 12, BR12).
    form.transform((data) => withBranch({
        ...data,
        vat_rate: orZero(data.vat_rate),
        discount: orZero(data.discount),
        discount_type: data.discount_type,
        // Left out entirely while the feature is off, so a stale value is never sent.
        round_off: props.roundOffEnabled && normalizeRoundOff(data.round_off) !== '' ? normalizeRoundOff(data.round_off) : undefined,
        bill_number: data.bill_number || undefined,
        supplier_pan: data.supplier_pan || undefined,
        project_id: data.project_id ?? undefined,
        expected_total: totals.value?.total,
        cash_amount: data.payment_mode === 'partial' ? orZero(data.cash_amount) : undefined,
        bank_amount: data.payment_mode === 'partial' ? orZero(data.bank_amount) : undefined,
        lines: data.lines.map((line) => ({
            account_id: line.account_id,
            amount: orZero(line.amount),
            vatable: line.vatable === true,
            narration: line.narration || undefined,
            // Only meaningful on a "capital" purchase; the server also
            // re-checks type === 'capital' before honouring it.
            create_asset: data.type === 'capital' && line.create_asset === true,
            asset_name: line.create_asset ? line.asset_name || undefined : undefined,
            depreciation_category: line.create_asset ? line.depreciation_category || undefined : undefined,
            depreciation_method: line.create_asset ? line.depreciation_method || undefined : undefined,
            depreciation_rate: line.create_asset ? orZero(line.depreciation_rate) : undefined,
            salvage_value: line.create_asset ? orZero(line.salvage_value) : undefined,
        })),
    })).post('/capital-purchases', {
        preserveScroll: true,
        onSuccess: () => emit('posted'),
        onError: scrollToServerError,
    });
}
</script>

<template>
    <div ref="pageRoot" class="flex flex-1 flex-col">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="text-base font-bold text-text-strong">New capital / service purchase</h3>
                <p class="text-xs text-text-muted">Record a long-term asset or service bill, such as equipment, furniture, rent or professional fees. Fields marked * are required. Totals update as you add lines.</p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">Cancel</Button>
        </div>

        <!-- Page-level server refusals; scrolled into view after a failed post
             because the totals bar (and its Post button) sits at the bottom. -->
        <div v-if="hasBanner" ref="bannerRef" class="mb-4 flex flex-col gap-2">
            <p v-if="form.errors.lines" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.lines }}
            </p>
            <p v-if="form.errors.expected_total" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.expected_total }}
            </p>
            <!-- With no branch picker on the form there is nowhere else to show a branch refusal. -->
            <p v-if="form.errors.branch_id && !showPicker" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.branch_id }}
            </p>
        </div>

        <form class="flex flex-1 flex-col gap-4" @submit.prevent="submit" @keydown.enter="blockEnterSubmit">
            <CapitalPurchaseCreateHeaderCard
                v-model:branch-id="branchId"
                :form="form"
                :supplier-options="supplierOptions"
                :supplier-required="supplierRequired"
                :can-add-supplier="canAddSupplier"
                :type-options="typeOptions"
                :project-options="projectOptions"
                :has-projects="projects.length > 0"
                :no-project-value="NO_PROJECT"
                :branch-options="branchOptions"
                :show-branch-picker="showPicker"
                @add-supplier="supplierModalOpen = true"
            />

            <Card variant="panel" class="!p-4">
                <template #title>Lines <span class="text-danger" aria-hidden="true">*</span></template>

                <CapitalPurchaseCreateLines
                    :lines="form.lines"
                    :errors="form.errors"
                    :purchase-type="form.type"
                    :account-options="accountOptions"
                    :depreciation-category-options="depreciationCategoryOptions"
                    :depreciation-method-options="depreciationMethodOptions"
                    @add="addLine"
                    @remove="removeLine"
                />

                <DismissibleAlert :message="previewError" />
            </Card>

            <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                <Card variant="panel" class="!p-4">
                    <template #title>
                        <div class="flex items-center gap-1">
                            <span>Payment</span>
                            <InfoTip text="Credit = you pay the supplier later and the amount goes on their account." />
                        </div>
                    </template>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <Label for="cp-payment-mode" class="mb-1">Payment type <span class="text-danger" aria-hidden="true">*</span></Label>
                            <Select
                                id="cp-payment-mode"
                                :model-value="form.payment_mode"
                                :options="paymentModeOptions"
                                :aria-describedby="form.errors.payment_mode ? 'cp-payment-mode-error' : undefined"
                                @update:model-value="(v) => (form.payment_mode = v)"
                            />
                            <p v-if="form.errors.payment_mode" id="cp-payment-mode-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.payment_mode }}</p>
                        </div>
                        <div v-if="showBankAccount">
                            <Label for="cp-bank-account" class="mb-1">Bank account <span class="text-danger" aria-hidden="true">*</span></Label>
                            <Combobox
                                id="cp-bank-account"
                                :model-value="form.bank_account_id"
                                :options="bankAccountOptions"
                                placeholder="Select bank account"
                                :aria-describedby="form.errors.bank_account_id ? 'cp-bank-account-error' : undefined"
                                @update:model-value="(v) => (form.bank_account_id = v)"
                            />
                            <p v-if="form.errors.bank_account_id" id="cp-bank-account-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_account_id }}</p>
                        </div>
                    </div>

                    <div v-if="showPartialSplit" class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <Label for="cp-cash-amount" class="mb-1">Paid in cash (Rs.)</Label>
                            <Input id="cp-cash-amount" v-model="form.cash_amount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" :aria-describedby="form.errors.cash_amount ? 'cp-cash-amount-error' : undefined" />
                            <p v-if="form.errors.cash_amount" id="cp-cash-amount-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.cash_amount }}</p>
                        </div>
                        <div>
                            <Label for="cp-bank-amount" class="mb-1">Paid by bank (Rs.)</Label>
                            <Input id="cp-bank-amount" v-model="form.bank_amount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" :aria-describedby="form.errors.bank_amount ? 'cp-bank-amount-error' : undefined" />
                            <p v-if="form.errors.bank_amount" id="cp-bank-amount-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_amount }}</p>
                        </div>
                    </div>
                </Card>

                <Card variant="panel" title="Notes" class="!p-4">
                    <Label for="cp-narration" class="mb-1">Narration</Label>
                    <Input id="cp-narration" v-model="form.narration" type="text" placeholder="Optional note kept with this purchase" :aria-describedby="form.errors.narration ? 'cp-narration-error' : undefined" />
                    <p v-if="form.errors.narration" id="cp-narration-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.narration }}</p>
                </Card>
            </div>

            <!-- Toggled from the sticky bar below; rendered here, directly above
                 the totals, so it never fights the floating bar for space. -->
            <Transition name="extras">
                <CapitalPurchaseCreateMoreOptions v-if="showMoreOptions" ref="moreOptionsPanel" :form="form" :store-options="storeOptions" :vat-rate-options="vatRateOptions" @toggle-discount-type="toggleHeaderDiscountType" />
            </Transition>

            <SaleCreateTotalsBar
                v-model:show-more-options="showMoreOptions"
                v-model:round-off="form.round_off"
                :totals="totals"
                :round-off-enabled="roundOffEnabled"
                :round-off-precision="roundOffPrecision"
                :total-before-round-off="totalBeforeRoundOff"
                :round-off-error="form.errors.round_off"
                :show-partial-fields="showPartialSplit"
                :partial-balanced="splitIsExact"
                :can-submit="canSubmit"
                :processing="form.processing"
                :submit-label="form.type === 'service' ? 'Create service purchase' : 'Create capital purchase'"
                processing-label="Saving..."
                total-label="Bill total"
                :more-options-label="`More options (store, supplier PAN, bill discount, VAT rate ${formatRateLabel(form.vat_rate)}%)`"
                :show-estimate="false"
                :show-print="false"
                cannot-submit-hint="Choose a date, add at least one line with an amount, and check the supplier, bank account and the cash and bank split to post."
                @cancel="requestCancel"
            />
        </form>

        <!-- Outside the bill's <form>: the quick-add has its own form and Enter
             in it must never reach blockEnterSubmit / post the bill. -->
        <SupplierQuickAddModal
            v-if="canAddSupplier"
            v-model:open="supplierModalOpen"
            :suppliers="suppliers"
            :areas="areas"
            @created="selectCreatedSupplier"
        />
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
