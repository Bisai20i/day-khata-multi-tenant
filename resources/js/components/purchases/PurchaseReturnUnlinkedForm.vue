<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import PurchaseReturnUnlinkedHeader from '@/components/purchases/PurchaseReturnUnlinkedHeader.vue';
import PurchaseReturnUnlinkedRefund from '@/components/purchases/PurchaseReturnUnlinkedRefund.vue';
import PurchaseReturnStagingRow from '@/components/purchases/PurchaseReturnStagingRow.vue';
import PurchaseReturnLinesTable from '@/components/purchases/PurchaseReturnLinesTable.vue';
import PurchaseReturnTotalsBar from '@/components/purchases/PurchaseReturnTotalsBar.vue';
import { addMoney, formatMoney, moneyEquals, parseMoney } from '@/lib/money';
import { todayInKathmandu } from '@/lib/format';
import { useBranchField } from '@/composables/useBranchField';
import { useConfirm } from '@/composables/useConfirm';
import {
    isFilledUnlinkedLine,
    scrollToServerError,
    unlinkedBlockedHint,
    unlinkedLineHint,
    unlinkedModeNeedsBank,
    unlinkedQuoteQuery,
    unlinkedRefundModeOptions,
} from '@/lib/purchaseReturnUnlinked';

/**
 * Unlinked purchase return (item 4): goods from opening stock, or bought
 * before go-live, that have no Purchase row to point at. The clerk names the
 * items, and the server values each line at the item's weighted average cost
 * unless a rate is typed here.
 *
 * The total always comes from the server (GET purchase-returns/unlinked/quote,
 * flags G-16): an average-cost line is priced there at 12 decimals, which the
 * browser cannot reproduce. The quoted total goes back as `expected_total`,
 * so if stock costs move between the quote and the save, the save is refused
 * and the clerk sees the new figure instead of booking a different one.
 */
const props = defineProps({
    suppliers: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    defaultVatRate: { type: String, default: '13.00' },
    // Branch picker (BranchFormOptions::props() on the server, plan 12).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Active projects for the optional project picker.
    projects: { type: Array, default: () => [] },
});

const emit = defineEmits(['cancel', 'posted']);

// Branches (plan 12, BR12): an unlinked return has no parent to inherit from,
// so a multi-branch company picks its branch here and the store list follows
// it. Everyone else submits exactly what they did before (withBranch()).
const { branchId, branchOptions, showPicker, withBranch, storesForBranch, keepStoreInBranch } = useBranchField(
    () => props.branchOptions,
    () => props.defaultBranchId,
);

const supplierOptions = computed(() => props.suppliers.map((supplier) => ({
    value: supplier.id,
    label: supplier.name,
    meta: supplier.is_combined ? 'Both' : undefined,
    metaClass: supplier.is_combined ? 'text-primary' : undefined,
})));
const storeOptions = computed(() => storesForBranch(props.stores).map((store) => ({ value: store.id, label: store.name })));
const bankAccountOptions = computed(() =>
    props.bankAccounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);
const itemOptions = computed(() =>
    props.items.map((item) => ({ value: item.id, label: item.name, searchValue: `${item.name} ${item.barcode ?? ''}` })),
);

const itemsById = computed(() => new Map(props.items.map((item) => [item.id, item])));

const form = useForm({
    date: todayInKathmandu(),
    supplier_id: null,
    store_id: null,
    reason: '',
    project_id: null,
    vat_rate: props.defaultVatRate,
    payment_mode: 'cash',
    bank_account_id: null,
    cash_amount: '',
    bank_amount: '',
    // Items only ever enter through the "Add item" staging row.
    lines: [],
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

function addLine(line) {
    form.lines.push(line);
}

function removeLine(index) {
    form.lines.splice(index, 1);

    // Server errors on rows are keyed by row position, which has just shifted.
    // Only those go; a header or refund message is still true. (clearErrors()
    // with no keys would wipe everything, so skip it when no row error exists.)
    const rowErrorKeys = Object.keys(form.errors).filter((key) => key.startsWith('lines'));

    if (rowErrorKeys.length > 0) {
        form.clearErrors(...rowErrorKeys);
    }
}

// Typed in the "Add item" row but not added yet: Cancel must ask about it too.
const stagingDirty = ref(false);

/**
 * Added rows that lack an item or a quantity (blanked or set to 0 after they
 * were added). They would be dropped from the quote and the payload while still
 * showing on screen, so Save stays off until each is completed or removed. A
 * blank rate is fine: such a line is valued at average cost.
 */
const incompleteLineCount = computed(() => form.lines.filter((line) => unlinkedLineHint(line) !== null).length);

/** The rows that carry an item and a quantity, each keeping its row index. */
const filledLines = computed(() => form.lines.map((line, index) => ({ line, index })).filter(({ line }) => isFilledUnlinkedLine(line)));

// ---------------------------------------------------------------------------
// Server quote
// ---------------------------------------------------------------------------

const quote = ref(null);
const quoteError = ref(null);
const quoting = ref(false);
let quoteTimer = null;
let quoteRequest = 0;

async function fetchQuote() {
    const request = ++quoteRequest;

    if (filledLines.value.length === 0 || !form.date) {
        quote.value = null;
        quoteError.value = null;
        quoting.value = false;
        return;
    }

    quoting.value = true;

    try {
        const query = unlinkedQuoteQuery(
            { date: form.date, vat_rate: form.vat_rate },
            filledLines.value.map(({ line }) => line),
        );
        const response = await fetch(`/purchase-returns/unlinked/quote?${query}`, { headers: { Accept: 'application/json' } });
        const body = await response.json();

        // A newer edit already asked again; this answer is for old lines.
        if (request !== quoteRequest) {
            return;
        }

        if (!response.ok) {
            quote.value = null;
            quoteError.value = body.message ?? 'The return could not be priced. Check the lines.';
            return;
        }

        quote.value = body;
        quoteError.value = null;
    } catch {
        if (request === quoteRequest) {
            quote.value = null;
            quoteError.value = 'Could not reach the server to price the return. Try again.';
        }
    } finally {
        if (request === quoteRequest) {
            quoting.value = false;
        }
    }
}

watch(
    () => [form.date, form.vat_rate, JSON.stringify(filledLines.value.map(({ line }) => line))],
    () => {
        clearTimeout(quoteTimer);
        quote.value = null;
        quoteTimer = setTimeout(fetchQuote, 300);
    },
);

onBeforeUnmount(() => clearTimeout(quoteTimer));

/** Quoted line value per FORM row index, so empty rows never shift the values. */
const lineValues = computed(() => {
    const values = {};

    if (!quote.value) {
        return values;
    }

    filledLines.value.forEach(({ index }, position) => {
        values[index] = quote.value.lines[position] ?? null;
    });

    return values;
});

const total = computed(() => quote.value?.total ?? null);

// ---------------------------------------------------------------------------
// Refund
// ---------------------------------------------------------------------------

const refundModeOptions = computed(() => unlinkedRefundModeOptions({ canSplit: total.value !== null, hasSupplier: !!form.supplier_id }));

// A mode that stops being offered (no exact total to split, supplier cleared)
// falls back to cash rather than silently posting something unavailable.
watch(refundModeOptions, (options) => {
    if (!options.some((option) => option.value === form.payment_mode)) {
        form.payment_mode = 'cash';
    }
});

const needsBank = computed(() => unlinkedModeNeedsBank(form.payment_mode));

/**
 * The cash + bank split has to land EXACTLY on the total (the server refuses
 * anything else through DocumentCalculator::assertExactSplit). Exact string
 * comparison, never a float subtraction inside a tolerance.
 */
const splitError = computed(() => {
    if (form.payment_mode !== 'partial' || total.value === null) {
        return null;
    }

    const cash = parseMoney(form.cash_amount === '' ? '0' : form.cash_amount);
    const bank = parseMoney(form.bank_amount === '' ? '0' : form.bank_amount);

    if (!cash.ok || !bank.ok) {
        return 'Enter the cash and bank amounts as plain rupee figures.';
    }

    const split = addMoney(cash.value, bank.value);

    return moneyEquals(split, total.value) ? null : `Cash plus bank is ${formatMoney(split)}, but ${formatMoney(total.value)} is due.`;
});

const canSubmit = computed(
    () =>
        !form.processing &&
        !quoting.value &&
        total.value !== null &&
        form.reason.trim() !== '' &&
        !splitError.value &&
        incompleteLineCount.value === 0,
);

const incompleteMessage = computed(() => {
    const count = incompleteLineCount.value;

    return count === 0
        ? ''
        : `${count} added item${count === 1 ? ' needs' : 's need'} a quantity. Complete ${count === 1 ? 'it' : 'them'} or remove ${count === 1 ? 'it' : 'them'} to save.`;
});

/** First reason Save is off, in canSubmit's own order (read out beside the disabled button). */
const blockedHint = computed(() =>
    unlinkedBlockedHint({
        quoting: quoting.value,
        hasTotal: total.value !== null,
        quoteError: quoteError.value,
        incompleteMessage: incompleteMessage.value,
        reasonFilled: form.reason.trim() !== '',
        splitError: splitError.value,
    }) ?? undefined,
);

const { confirm } = useConfirm();

/** Anything entered, in the form or typed in the "Add item" row but not added yet. */
function isDirty() {
    return form.isDirty || stagingDirty.value;
}

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    if (isDirty()) {
        const discard = await confirm({
            title: 'Discard this purchase return?',
            message: 'The items and details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard return',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;
    }
    emit('cancel');
}

/**
 * Enter in a combobox text box with no highlighted option must not post the
 * return. Reka stops the event itself when it picks a highlighted option, so
 * only the leftover Enter reaches this handler.
 */
function blockComboboxEnterSubmit(event) {
    if (event.target?.getAttribute?.('role') === 'combobox') {
        event.preventDefault();
    }
}

// The page's own Cancel button and mode switch (Returns/Create.vue) ask the same question.
defineExpose({ requestCancel, isDirty });

const summary = computed(() => {
    if (incompleteMessage.value) {
        return incompleteMessage.value;
    }

    if (quote.value) {
        return '';
    }

    return quoting.value ? 'Working out the total...' : 'Add an item and a quantity to see the total.';
});

// A failed post puts its banner at the top of a long form, out of sight.
const formEl = ref(null);
const bannerEl = ref(null);
const hasBanner = computed(() => !!(form.errors.lines || form.errors.expected_total || (form.errors.branch_id && !showPicker.value)));

watch(
    () => form.processing,
    (processing) => {
        if (processing || Object.keys(form.errors).length === 0) {
            return;
        }

        // The banner when there is one, otherwise the first field error.
        nextTick(() => scrollToServerError(bannerEl.value, formEl.value));
    },
);

function submit() {
    // withBranch(): branch_id only when the picker shows (plan 12, BR12).
    form.transform((data) => withBranch({
        date: data.date,
        supplier_id: data.supplier_id || null,
        store_id: data.store_id || null,
        reason: data.reason,
        project_id: data.project_id || null,
        vat_rate: data.vat_rate === '' ? null : data.vat_rate,
        payment_mode: data.payment_mode,
        bank_account_id: unlinkedModeNeedsBank(data.payment_mode) ? data.bank_account_id || null : null,
        cash_amount: data.payment_mode === 'partial' ? data.cash_amount || '0' : null,
        bank_amount: data.payment_mode === 'partial' ? data.bank_amount || '0' : null,
        expected_total: total.value,
        // Quantities and rates go out as typed, never through Number().
        lines: data.lines
            .filter((line) => isFilledUnlinkedLine(line))
            .map((line) => ({
                item_id: line.item_id,
                item_unit_id: line.item_unit_id || null,
                quantity: line.quantity,
                rate: line.rate === '' ? null : line.rate,
            })),
    })).post('/purchase-returns/unlinked', {
        preserveScroll: true,
        onSuccess: () => emit('posted'),
        // A "total changed" refusal means costs moved: price it again.
        onError: () => fetchQuote(),
    });
}
</script>

<template>
    <form ref="formEl" class="flex flex-1 flex-col gap-4" @keydown.enter="blockComboboxEnterSubmit" @submit.prevent="submit">
        <div v-if="hasBanner" ref="bannerEl" class="flex flex-col gap-2">
            <p v-if="form.errors.lines" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.lines }}
            </p>
            <p v-if="form.errors.expected_total" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.expected_total }}
            </p>
            <!-- A branch refusal when there is no picker to show it on (plan 12). -->
            <p v-if="form.errors.branch_id && !showPicker" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.branch_id }}
            </p>
        </div>

        <PurchaseReturnUnlinkedHeader
            v-model:branch-id="branchId"
            :form="form"
            :supplier-options="supplierOptions"
            :store-options="storeOptions"
            :projects="projects"
            :show-picker="showPicker"
            :branch-options="branchOptions"
        />

        <Card variant="panel" class="!p-4">
            <template #title>
                <div class="flex items-center gap-1">
                    <span>Items to return <span class="text-danger">*</span></span>
                    <InfoTip
                        text="Leave the rate blank to value a line at the item's weighted average cost on the return date. Quantities are in the unit picked on that line."
                    />
                </div>
            </template>

            <PurchaseReturnStagingRow
                :item-options="itemOptions"
                :items-by-id="itemsById"
                @add="addLine"
                @staging-dirty="(dirty) => (stagingDirty = dirty)"
            />

            <PurchaseReturnLinesTable
                :lines="form.lines"
                :errors="form.errors"
                :item-options="itemOptions"
                :items-by-id="itemsById"
                :line-values="lineValues"
                @remove="removeLine"
            />

            <p v-if="quoteError" class="mt-2 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ quoteError }}
            </p>
        </Card>

        <PurchaseReturnUnlinkedRefund
            :form="form"
            :refund-mode-options="refundModeOptions"
            :bank-account-options="bankAccountOptions"
            :needs-bank="needsBank"
        />

        <PurchaseReturnTotalsBar
            :quote="quote"
            :summary="summary"
            :split-error="splitError"
            :can-submit="canSubmit"
            :blocked-hint="blockedHint"
            :processing="form.processing"
            @cancel="requestCancel"
        />
    </form>
</template>
