<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import DismissibleAlert from '@/components/ui/DismissibleAlert.vue';
import Button from '@/components/ui/Button.vue';
import CapitalSaleCreateHeaderCard from '@/components/sales/CapitalSaleCreateHeaderCard.vue';
import CapitalSaleCreateLinesTable from '@/components/sales/CapitalSaleCreateLinesTable.vue';
import CapitalSaleCreatePaymentNotes from '@/components/sales/CapitalSaleCreatePaymentNotes.vue';
import CapitalSaleCreateMoreOptions from '@/components/sales/CapitalSaleCreateMoreOptions.vue';
import SaleCreateTotalsBar from '@/components/sales/SaleCreateTotalsBar.vue';
import { addMoney, calculateDocument, moneyEquals, parseMoney } from '@/lib/money';
import { todayInKathmandu } from '@/lib/format';
import { normalizeRoundOff, roundOffLimitError, totalBeforeRoundOff as totalBeforeRoundOffOf } from '@/lib/roundOff';
import { useConfirm } from '@/composables/useConfirm';
import { useDocumentBranchStore } from '@/composables/useDocumentBranchStore';

const props = defineProps({
    customers: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    defaultVatRate: { type: String, default: '13.00' },
    // Round Off box: only while the tenant has the feature switched on
    // (Settings > Round off); the step is the tenant's chosen precision.
    roundOffEnabled: { type: Boolean, default: false },
    roundOffPrecision: { type: String, default: '1' },
    // Branch picker (BranchFormOptions::props()); empty unless the company
    // runs several branches.
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Active projects ({ id, code, name }); empty hides the project picker.
    projects: { type: Array, default: () => [] },
});

const emit = defineEmits(['cancel', 'posted']);
const { confirm } = useConfirm();

const accountOptions = computed(() =>
    props.accounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);

function emptyLine() {
    return { account_id: null, amount: '', narration: '', vatable: true };
}

const form = useForm({
    customer_id: null,
    store_id: null,
    date: todayInKathmandu(),
    narration: '',
    payment_mode: 'cash',
    bank_account_id: null,
    cash_amount: '',
    bank_amount: '',
    vat_rate: props.defaultVatRate,
    // Signed Round Off (+ adds to the bill, - reduces it); blank means none.
    round_off: '',
    // Optional project; every line of the invoice's voucher is tagged with it.
    project_id: null,
    lines: [emptyLine()],
});

// Branch of the invoice (plan 12, BR12): hidden, and left out of the payload,
// unless the company runs several branches and the user may pick. The store
// dropdown offers only the branch's stores and follows a branch change.
const { branchId, showPicker, withBranch, storeChoices } = useDocumentBranchStore({
    branchOptions: () => props.branchOptions,
    defaultBranchId: () => props.defaultBranchId,
    stores: () => props.stores,
    getStoreId: () => form.store_id,
    setStoreId: (id) => {
        form.store_id = id;
    },
});
const storeOptions = computed(() => storeChoices.value.map((s) => ({ value: s.id, label: s.name })));

// A store the branch picked for a fresh form is not something the user typed,
// so it must not make Cancel ask about unsaved changes (same as Sales/Create).
form.defaults('store_id', form.store_id);

function addLine() {
    form.lines.push(emptyLine());
}

function removeLine(index) {
    form.lines.splice(index, 1);
}

/** Blank means "nothing entered yet", which the calculator reads as zero. */
function orZero(value) {
    return value === '' || value === null || value === undefined ? '0' : String(value);
}

// A capital sale has no items and no units, so every line is quantity 1 at a
// rate of the line amount - the same shape the server hands DocumentCalculator.
// VAT is computed from the vatable lines and the rate; it used to be a number
// the user typed with nothing tying it to the lines (audit P0-20).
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
            discount: '0',
            discount_type: 'flat',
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

const hasLineInput = computed(() => form.lines.some((line) => line.amount !== ''));

const previewError = computed(
    () => roundOffError.value ?? (!preview.value.ok && hasLineInput.value ? preview.value.message : null),
);

const showBankAccount = computed(() => form.payment_mode === 'bank' || form.payment_mode === 'partial');
const showPartialSplit = computed(() => form.payment_mode === 'partial');
const customerRequired = computed(() => form.payment_mode === 'credit' || form.payment_mode === 'partial');

// Exact to the paisa, no tolerance: the server refuses anything else, and the
// old 0.01 tolerance left the difference sitting on the customer's ledger
// forever (audit P0-4).
const splitIsExact = computed(() => {
    if (!showPartialSplit.value || !totals.value) return true;

    const cash = parseMoney(orZero(form.cash_amount));
    const bank = parseMoney(orZero(form.bank_amount));
    if (!cash.ok || !bank.ok) return false;

    return moneyEquals(addMoney(cash.value, bank.value), totals.value.total);
});

// The VAT rate sits behind "More options", where it can be closed while
// blank; a blank rate must still block saving as its `required` input did.
const canSubmit = computed(
    () =>
        preview.value.ok &&
        !!form.date &&
        form.vat_rate !== '' &&
        form.vat_rate !== null &&
        splitIsExact.value &&
        (!customerRequired.value || !!form.customer_id) &&
        (!showBankAccount.value || !!form.bank_account_id) &&
        !form.processing,
);

// The VAT rate lives in the More options panel; a refusal on it is shown above
// the form while the panel is closed.
const showMoreOptions = ref(false);

// A server refusal on the VAT rate would otherwise be invisible behind the
// closed panel, so the panel opens itself to show it.
watch(
    () => form.errors.vat_rate,
    (error) => {
        if (error) showMoreOptions.value = true;
    },
);

// The page-level refusals (lines, expected total, branch) sit at the top while
// the sticky Post bar is at the bottom, so after a failed post bring the first
// message into view. The VAT rate error lives in the More options panel.
const pageRoot = ref(null);
const errorBanners = ref(null);
const moreOptionsPanel = ref(null);

/**
 * Scrolls the first server refusal into view: a page-level banner, else the
 * More options panel (VAT rate), else the first visible alert anywhere on the
 * form (a header field, a line on an off-screen row, a payment field).
 */
async function scrollToServerError() {
    await nextTick();

    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const firstVisibleAlert = (root) =>
        Array.from(root?.querySelectorAll('[role="alert"]') ?? []).find((el) => el.getClientRects().length > 0);

    const target =
        firstVisibleAlert(errorBanners.value) ??
        (form.errors.vat_rate ? moreOptionsPanel.value?.$el : null) ??
        firstVisibleAlert(pageRoot.value);

    target?.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
}

watch(
    () => form.errors,
    (errors) => {
        if (Object.keys(errors).length > 0) scrollToServerError();
    },
);

/**
 * Enter in a text field (a customer / account combobox with nothing
 * highlighted, the date, an amount, a narration) or a checkbox must not post
 * the whole sale. A combobox with a highlighted option handles and stops Enter
 * itself (reka-ui's Listbox), so picking with Enter still works; buttons and
 * selects are not guarded.
 */
function blockEnterSubmit(event) {
    if (event.target instanceof HTMLInputElement) event.preventDefault();
}

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    if (form.isDirty) {
        const discard = await confirm({
            title: 'Discard this capital sale?',
            message: 'The assets and details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard capital sale',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;
    }
    emit('cancel');
}

function submit() {
    form.transform((data) => withBranch({
        ...data,
        vat_rate: orZero(data.vat_rate),
        // Left out entirely while the feature is off, so a stale value is never sent.
        round_off: props.roundOffEnabled && normalizeRoundOff(data.round_off) !== '' ? normalizeRoundOff(data.round_off) : undefined,
        project_id: data.project_id ?? undefined,
        expected_total: totals.value?.total,
        cash_amount: data.payment_mode === 'partial' ? orZero(data.cash_amount) : undefined,
        bank_amount: data.payment_mode === 'partial' ? orZero(data.bank_amount) : undefined,
        lines: data.lines.map((line) => ({
            account_id: line.account_id,
            amount: orZero(line.amount),
            vatable: line.vatable === true,
            narration: line.narration || undefined,
        })),
    })).post('/capital-sales', {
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
                <h3 class="text-base font-bold text-text-strong">New capital sale</h3>
                <p class="text-xs text-text-muted">
                    Fields marked * are required. Selling a business asset (not regular stock): pick the asset account sold on each line; any gain or loss is posted for you.
                </p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">Cancel</Button>
        </div>

        <div ref="errorBanners">
            <p v-if="form.errors.lines" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.lines }}
            </p>
            <p v-if="form.errors.expected_total" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.expected_total }}
            </p>
            <p v-if="form.errors.branch_id && !showPicker" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.branch_id }}
            </p>
            <p v-if="!showMoreOptions && form.errors.vat_rate" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.vat_rate }}
            </p>
            <p v-if="!showMoreOptions && (form.vat_rate === '' || form.vat_rate === null)" class="mb-4 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-sm text-warning-text" role="status">
                The VAT rate is blank, so this sale cannot be posted. Open More options and enter a rate.
            </p>
        </div>

        <form class="flex flex-1 flex-col gap-4" @submit.prevent="submit" @keydown.enter="blockEnterSubmit">
            <CapitalSaleCreateHeaderCard
                v-model:branch-id="branchId"
                :form="form"
                :customers="customers"
                :store-options="storeOptions"
                :projects="projects"
                :customer-required="customerRequired"
                :branch-options="branchOptions"
                :show-branch-picker="showPicker"
            />

            <Card variant="panel" title="Items" class="!p-4">
                <CapitalSaleCreateLinesTable
                    :lines="form.lines"
                    :errors="form.errors"
                    :account-options="accountOptions"
                    @add="addLine"
                    @remove="removeLine"
                />

                <DismissibleAlert :message="previewError" />
            </Card>

            <CapitalSaleCreatePaymentNotes
                :form="form"
                :account-options="accountOptions"
                :show-bank-account="showBankAccount"
                :show-partial-split="showPartialSplit"
            />

            <Transition name="extras">
                <CapitalSaleCreateMoreOptions v-if="showMoreOptions" ref="moreOptionsPanel" :form="form" />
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
                submit-label="Post capital sale"
                processing-label="Posting..."
                total-label="Capital sale total"
                more-options-label="More options (VAT rate)"
                :show-estimate="false"
                :show-print="false"
                cannot-submit-hint="Choose a customer and date, add at least one line with an amount, and check the VAT rate and the cash and bank split to post."
                @cancel="requestCancel"
            />
        </form>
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
