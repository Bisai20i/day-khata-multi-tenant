<script setup>
import { computed, nextTick, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Label from '@/components/ui/Label.vue';
import QuotationCreateHeaderCard from '@/components/sales/QuotationCreateHeaderCard.vue';
import QuotationCreateMoreOptions from '@/components/sales/QuotationCreateMoreOptions.vue';
import SaleCreateStagingRow from '@/components/sales/SaleCreateStagingRow.vue';
import SaleCreateLinesTable from '@/components/sales/SaleCreateLinesTable.vue';
import SaleCreateTotalsBar from '@/components/sales/SaleCreateTotalsBar.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';
import { useBranchField } from '@/composables/useBranchField';
import { useConfirm } from '@/composables/useConfirm';
import { useSaleCreateItems } from '@/composables/useSaleCreateItems';
import { calculateDocument } from '@/lib/money';
import { emptyLine, enteredQuantity } from '@/lib/saleCreate';
import { todayInKathmandu } from '@/lib/format';

/**
 * Same layout as Sales/Create.vue (header card, staging row + "On this
 * quotation" table, sticky totals bar), reusing its components. A quotation
 * only stores item, quantity, rate and a flat rupee discount per line plus a
 * flat header discount and a VAT rate, so unit, bonus, MRP and % discount are
 * switched off rather than shown and silently dropped.
 *
 * Every rupee shown comes from calculateDocument(), the mirror of the server's
 * DocumentCalculator; its total is submitted as `expected_total` and the save
 * is refused if the server arrives at anything else (C8).
 */
const props = defineProps({
    customers: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    quotation: { type: Object, default: null },
    // The company's VAT rate. A sale is always billed at it, so every quotation
    // is priced at it too: a new one starts there, and saving an old one
    // re-stamps it.
    defaultVatRate: { type: String, default: '13' },
    // Branch picker of a new quotation (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const emit = defineEmits(['cancel', 'saved']);
const { confirm } = useConfirm();

// Branch: a new quotation picks one (hidden, and left out of the payload,
// unless the company runs several branches and the user may pick); an
// existing one keeps the branch it was created in, shown read-only. A
// quotation has no store; converting it bills the sale in the same branch.
const { branchId, showPicker, withBranch } = useBranchField(
    () => props.branchOptions,
    () => props.defaultBranchId,
);

function linesFromQuotation() {
    if (!props.quotation) return [];

    return props.quotation.lines.map((line) => ({
        ...emptyLine(),
        item_id: line.item_id,
        quantity: String(line.quantity),
        rate: String(line.rate),
        discount: String(line.discount),
    }));
}

const form = useForm({
    customer_id: props.quotation?.customer_id ?? null,
    date: props.quotation?.date?.slice(0, 10) ?? todayInKathmandu(),
    discount: props.quotation ? String(props.quotation.discount) : '',
    vat_rate: props.defaultVatRate,
    reference_number: props.quotation?.reference_number ?? '',
    narration: props.quotation?.narration ?? '',
    // Items only ever enter through the "Add item" staging row.
    lines: linesFromQuotation(),
});

// An older quotation saved at a rate the company no longer uses: saving it
// re-prices it at the current rate, so say so up front.
const vatRateChanged = computed(() => props.quotation !== null && String(props.quotation.vat_rate) !== props.defaultVatRate);

/** Blank means "nothing entered yet", which the calculator reads as zero. */
function orZero(value) {
    return value === '' || value === null || value === undefined ? '0' : String(value);
}

// The item pickers and the line actions are the sale's; a quotation has no
// MRP entry, so only the item lookups and selectLineItem (rate prefill) matter.
const { itemOptions, itemsById, selectLineUnit, selectLineItem, applyLineMrp } = useSaleCreateItems({
    get items() {
        return props.items;
    },
    get invoiceSettings() {
        return { default_vat_rate: orZero(form.vat_rate) };
    },
});

// Whether a line is vatable is the item's property, never something the user
// picks here - that keeps the preview splitting the subtotal the way the
// server (and the sale this quotation converts into) will.
const preview = computed(() =>
    calculateDocument(
        form.lines.map((line) => ({
            quantity: line.quantity,
            rate: line.rate,
            discount: line.discount,
            discount_type: 'flat',
            vatable: itemsById.value[line.item_id]?.is_vatable === true || itemsById.value[line.item_id]?.is_vatable === 1,
            conversion_factor: '1',
        })),
        {
            vat_rate: orZero(form.vat_rate),
            discount: orZero(form.discount),
            discount_type: 'flat',
        },
    ),
);

const totals = computed(() => (preview.value.ok ? preview.value.totals : null));

// A quotation line must be a positive quantity (the server refuses anything
// below 0.0001). The staging row's Add button lets 0 or a negative through, so
// catch it here, as a text check - no float parsing of money.
function isPositiveQuantity(value) {
    const text = String(value ?? '').trim();
    return /^\d*\.?\d*$/.test(text) && /[1-9]/.test(text);
}

const badQuantityLines = computed(() => form.lines.filter((line) => line.item_id && !isPositiveQuantity(line.quantity)));

/** Item names of some lines, for the messages below. */
function lineNames(lines) {
    return lines.map((line) => itemsById.value[line.item_id]?.name ?? 'an item').join(', ');
}

/** Digits with at most one dot; anything else ("1e3", a sign, letters) is not a plain number. */
function isPlainNumberText(value) {
    return /^\d*\.?\d*$/.test(String(value ?? '').trim());
}

const previewError = computed(() => {
    if (badQuantityLines.value.length > 0) {
        const notPlain = badQuantityLines.value.filter((line) => !isPlainNumberText(line.quantity));
        const notPositive = badQuantityLines.value.filter((line) => isPlainNumberText(line.quantity));
        const messages = [];

        if (notPlain.length > 0) {
            messages.push(`Enter the quantity as a plain number above zero for ${lineNames(notPlain)}.`);
        }
        if (notPositive.length > 0) {
            messages.push(`Quantity must be more than zero for ${lineNames(notPositive)}.`);
        }

        return messages.join(' ');
    }

    if (preview.value.ok) return null;

    // Items with no sale price are added with a blank rate, which the
    // calculator rejects for the whole quotation - say so.
    const unpriced = form.lines.filter((line) => line.item_id && (line.rate === '' || line.rate === null));
    if (unpriced.length > 0) {
        return `Enter a rate for ${lineNames(unpriced)} to see the total.`;
    }

    return form.lines.length > 0 ? preview.value.message : null;
});

const canSubmit = computed(() => !form.processing && !!form.customer_id && !!form.date && form.lines.length > 0 && badQuantityLines.value.length === 0 && !!totals.value);

// Header discount and VAT rate live in the More options panel, open by
// default when editing so a saved discount is never hidden.
const showMoreOptions = ref(props.quotation !== null);
const optionsError = computed(() => form.errors.discount || form.errors.vat_rate || null);

// An item typed (or a quantity entered) in the staging row but never added is
// not in form.lines, so form.isDirty cannot see it. Cancel must still ask.
const stagingDirty = ref(false);

// Server-side refusals show as banners at the top of the form, or as a message
// beside the field or line, all scrolled out of view when the Save button is
// pressed. revealRefusal() runs from every refused post (onError) rather than
// from a watch, so a repeated identical message is brought into view again too.
const errorBannersEl = ref(null);
const formEl = ref(null);
const moreOptionsEl = ref(null);

function scrollIntoViewGently(el) {
    if (!el?.scrollIntoView) return;

    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
    el.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
}

/** First field or line message actually on screen (a hidden panel's is not). */
function firstVisibleAlert() {
    return [...(formEl.value?.querySelectorAll('[role="alert"]') ?? [])].find((el) => el.getClientRects().length > 0) ?? null;
}

async function revealRefusal() {
    // A refused discount or VAT rate lives inside the collapsed panel: open it
    // so the field and its message are in front of the user, not just a banner.
    if (optionsError.value) showMoreOptions.value = true;

    await nextTick();

    if (errorBannersEl.value?.childElementCount > 0) {
        scrollIntoViewGently(errorBannersEl.value);
        return;
    }

    const alert = firstVisibleAlert();
    const panel = moreOptionsEl.value?.$el;
    scrollIntoViewGently(panel && alert && panel.contains(alert) ? panel : alert);
}

// Enter in a plain header input (date, reference, narration, discount) must not
// post the quotation. The items card handles Enter itself (data-enter-self);
// buttons, selects and textareas keep their own Enter behaviour.
const BUTTON_INPUT_TYPES = ['button', 'submit', 'reset', 'image'];

function guardEnterSubmit(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || BUTTON_INPUT_TYPES.includes(target.type)) return;
    if (target.closest('[data-enter-self]')) return;

    event.preventDefault();
}

/** Cancel straight away when nothing changed, otherwise ask before discarding. */
async function requestCancel() {
    if (form.isDirty || stagingDirty.value) {
        const discard = await confirm({
            title: props.quotation ? 'Discard your changes?' : 'Discard this quotation?',
            message: 'The items and details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;
    }
    emit('cancel');
}

function submit() {
    if (!totals.value) return;

    const expectedTotal = totals.value.total;

    form.transform((data) => {
        const payload = {
            ...data,
            discount: orZero(data.discount),
            vat_rate: orZero(data.vat_rate),
            expected_total: expectedTotal,
            lines: data.lines.map((line) => ({
                item_id: line.item_id,
                quantity: enteredQuantity(line.quantity),
                rate: orZero(line.rate),
                discount: orZero(line.discount),
            })),
        };

        // An edit never moves the quotation to another branch.
        return props.quotation ? payload : withBranch(payload);
    });

    const options = {
        preserveScroll: true,
        onSuccess: () => emit('saved'),
        onError: revealRefusal,
    };

    if (props.quotation) {
        form.put(`/quotations/${props.quotation.id}`, options);
    } else {
        form.post('/quotations', options);
    }
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="flex items-center gap-2 text-base font-bold text-text-strong">
                    {{ quotation ? 'Edit quotation' : 'New quotation' }}
                    <BranchBadge v-if="quotation" :branch-id="quotation.branch_id ?? null" />
                </h3>
                <p class="text-xs text-text-muted">Fields marked * are required. Totals update as you add items.</p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">Cancel</Button>
        </div>

        <p v-if="vatRateChanged" class="mb-4 border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-sm text-text-strong" role="status">
            This quotation was saved at {{ quotation.vat_rate }}% VAT. The company rate is now {{ defaultVatRate }}%, so saving will re-price it at {{ defaultVatRate }}%.
        </p>
        <div ref="errorBannersEl">
            <p v-if="form.errors.lines" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.lines }}
            </p>
            <p v-if="form.errors.expected_total" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.expected_total }}
            </p>
            <!-- Branch refusal: shown here whenever the picker is not on screen. -->
            <p v-if="!showPicker && form.errors.branch_id" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ form.errors.branch_id }}
            </p>
            <p v-if="!showMoreOptions && optionsError" class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                {{ optionsError }}
            </p>
        </div>

        <form ref="formEl" class="flex flex-1 flex-col gap-4" @submit.prevent="submit" @keydown.enter="guardEnterSubmit">
            <QuotationCreateHeaderCard
                v-model:branch-id="branchId"
                :form="form"
                :customers="customers"
                :branch-options="branchOptions"
                :show-branch-picker="!quotation && showPicker"
            />

            <Card variant="panel" title="Items" class="!p-4">
                <div data-enter-self>
                    <SaleCreateStagingRow
                        :item-options="itemOptions"
                        :items-by-id="itemsById"
                        :select-item="selectLineItem"
                        :select-unit="selectLineUnit"
                        :apply-mrp="applyLineMrp"
                        :allow-percent-discount="false"
                        :allow-negative-quantity="false"
                        :allow-add-item="false"
                        scrollable
                        block-enter-submit
                        @add="(line) => form.lines.push(line)"
                        @dirty-change="(dirty) => (stagingDirty = dirty)"
                    />
                    <p v-if="stagingDirty" class="mt-2 bg-warning-bg px-3 py-2 text-xs font-semibold text-warning-text" role="status">
                        An item is typed but not added yet. Press "Add item" to put it on the quotation.
                    </p>

                    <SaleCreateLinesTable
                        :lines="form.lines"
                        :errors="form.errors"
                        :item-options="itemOptions"
                        :items-by-id="itemsById"
                        :totals="totals"
                        :select-item="selectLineItem"
                        :select-unit="selectLineUnit"
                        :apply-mrp="applyLineMrp"
                        :allow-percent-discount="false"
                        :allow-negative-quantity="false"
                        document-label="quotation"
                        show-line-errors
                        scrollable
                        block-enter-submit
                        @remove="(index) => form.lines.splice(index, 1)"
                    />
                </div>

                <p v-if="previewError" class="mt-2 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger">
                    {{ previewError }}
                </p>
            </Card>

            <Card variant="panel" title="Notes" class="!p-4">
                <Label for="quotation-narration" class="mb-1">Narration</Label>
                <Input id="quotation-narration" v-model="form.narration" type="text" placeholder="Optional" />
                <p v-if="form.errors.narration" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.narration }}</p>
            </Card>

            <Transition name="extras">
                <QuotationCreateMoreOptions v-if="showMoreOptions" ref="moreOptionsEl" :form="form" />
            </Transition>

            <SaleCreateTotalsBar
                v-model:show-more-options="showMoreOptions"
                :totals="totals"
                :can-submit="canSubmit"
                :processing="form.processing"
                submit-label="Save quotation"
                processing-label="Saving..."
                total-label="Quotation total"
                more-options-label="More options (whole-quotation discount, VAT rate)"
                :show-estimate="false"
                :show-print="false"
                cannot-submit-hint="Choose a customer and date and add at least one item with a quantity above zero to save."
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
