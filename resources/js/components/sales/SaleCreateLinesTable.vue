<script setup>
import { computed, ref } from 'vue';
import { X } from '@lucide/vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import { formatMoney, formatQuantity } from '@/lib/money';
import { stockStatus, toggleDiscountTypeOn, unitOptionsFor } from '@/lib/saleCreate';
import { useStockScopeLabel } from '@/composables/useStockScopeLabel';
import { fillLabel } from '@/lib/salesEntryLabels';

// The lines already committed to the bill. selectItem/selectUnit/applyMrp are
// the generic line actions from useSaleCreateItems(); `lines` and `errors`
// are the parent form's own, edited in place through v-model.
const props = defineProps({
    // Translator for the fixed wording; the sales entry screens pass theirs.
    tr: { type: Function, default: fillLabel },
    lines: { type: Array, default: () => [] },
    errors: { type: Object, default: () => ({}) },
    itemOptions: { type: Array, default: () => [] },
    itemsById: { type: Object, default: () => ({}) },
    showLineExtras: { type: Boolean, default: false },
    effectiveVatRate: { type: String, default: '0' },
    totals: { type: Object, default: null },
    selectItem: { type: Function, required: true },
    selectUnit: { type: Function, required: true },
    applyMrp: { type: Function, required: true },
    // Same switches as SaleCreateStagingRow: quotations store a flat rupee
    // line discount and a strictly positive quantity.
    allowPercentDiscount: { type: Boolean, default: true },
    allowNegativeQuantity: { type: Boolean, default: true },
    // What the lines belong to, for the heading and hints ("bill", "quotation").
    documentLabel: { type: String, default: 'bill' },
    // Opt-in extras (quotations), all off by default so the sale's markup and
    // behaviour are untouched: showLineErrors shows the server's
    // `lines.N.discount` error, flags invalid fields (aria-invalid, red
    // border) and announces every line error as an alert; scrollable scrolls the grid sideways on a narrow screen;
    // blockEnterSubmit stops Enter in an item search with nothing highlighted
    // from submitting the form.
    showLineErrors: { type: Boolean, default: false },
    scrollable: { type: Boolean, default: false },
    blockEnterSubmit: { type: Boolean, default: false },
});

defineEmits(['remove']);

// "Stock (this branch):" in a multi-branch company, plain "Stock:" otherwise.
const { withStockScope } = useStockScopeLabel();

// Narrow screens (opt-in): the grids keep this width and the wrapper scrolls.
const scrollClass = computed(() => {
    if (!props.scrollable) return undefined;

    return props.showLineExtras ? 'min-w-[64rem]' : 'min-w-[52rem]';
});

/** Stops Enter in an item search box submitting the form (opt-in). */
function onItemEnter(event) {
    if (props.blockEnterSubmit && event.target?.tagName === 'INPUT') {
        event.preventDefault();
    }
}

const lineGridColumns = computed(() =>
    props.showLineExtras
        ? 'minmax(0,1fr) 80px 100px 80px 100px 120px 130px 140px 28px'
        : 'minmax(0,1fr) 80px 100px 120px 130px 140px 28px',
);

/** A line's own total, or null while the line is still incomplete. */
function lineTotal(index) {
    return props.totals ? props.totals.lines[index].line_total : null;
}

function lineDiscountAmount(index) {
    return props.totals ? props.totals.lines[index].discount_amount : null;
}

function toggleLineDiscountType(index) {
    toggleDiscountTypeOn(props.lines[index], lineDiscountAmount(index));
}

// --- Enter key: advance, never submit --------------------------------------
// On an already-added row, Enter just walks Qty -> Rate -> Discount; there's
// no line left to auto-create at the end since new items only ever enter
// through the staging panel.
const LINE_FIELDS = ['quantity', 'rate', 'discount'];
const linesEl = ref(null);

function focusLineField(index, field) {
    const target = linesEl.value?.querySelector(`[data-line-field="${field}-${index}"] input`);
    target?.focus();
    target?.select?.();
}

function onLineEnter(index, field) {
    const position = LINE_FIELDS.indexOf(field);
    if (position < LINE_FIELDS.length - 1) {
        focusLineField(index, LINE_FIELDS[position + 1]);
    }
}
</script>

<template>
    <div>
        <div class="my-4 border-t border-border" />

        <div class="mb-3 flex items-center gap-1.5">
            <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">{{ tr('On this {doc}', { doc: documentLabel }) }}</span>
            <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ lines.length }}</span>
        </div>

        <p v-if="lines.length === 0" class="py-6 text-center text-sm text-text-faint">
            {{ tr('No items yet. Search or scan an item above, enter quantity and rate, then press "Add item" (or Enter) to put it on the {doc}.', { doc: documentLabel }) }}
        </p>

        <div v-else ref="linesEl" :class="scrollable ? '-mx-1 overflow-x-auto px-1' : undefined">
            <div
                class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase transition-[grid-template-columns] duration-150"
                :class="scrollClass"
                :style="{ gridTemplateColumns: lineGridColumns }"
            >
                <span>{{ tr('Item') }}</span>
                <span>{{ tr('Unit') }}</span>
                <span class="text-right">{{ tr('Qty') }}</span>
                <template v-if="showLineExtras">
                    <span>{{ tr('Bonus (free)') }}</span>
                    <span>{{ tr('MRP (incl. VAT)') }}</span>
                </template>
                <span class="text-right">{{ tr('Rate') }}</span>
                <span class="text-right">{{ tr('Discount') }}</span>
                <span class="text-right">{{ tr('Amount') }}</span>
                <span class="sr-only">{{ tr('Remove') }}</span>
            </div>

            <div
                v-for="(line, index) in lines"
                :key="index"
                class="mb-2 grid items-start gap-2 transition-[grid-template-columns] duration-150"
                :class="scrollClass"
                :style="{ gridTemplateColumns: lineGridColumns }"
            >
                <div @keydown.enter="onItemEnter">
                    <Combobox
                        :model-value="line.item_id"
                        :aria-label="tr('Item for line {n}', { n: index + 1 })"
                        :options="itemOptions"
                        :placeholder="tr('Select item')"
                        @update:model-value="(v) => selectItem(line, v)"
                    />
                    <!-- Stock is always quoted in the item's own base unit
                         with that unit named, plus the conversion factor
                         when the line is entered in an alternate unit -
                         the cashier can see both numbers instead of a
                         base-unit figure silently labelled as Boxes. A
                         coloured badge (not just text) flags low/out of
                         stock, alongside the line's own VAT status. -->
                    <p v-if="itemsById[line.item_id]?.current_stock != null" class="mt-1 flex flex-wrap items-center gap-1">
                        <span
                            v-if="stockStatus(itemsById[line.item_id])"
                            class="inline-flex px-1.5 py-0.5 text-[10px] font-bold"
                            :class="stockStatus(itemsById[line.item_id]) === 'out' ? 'bg-danger-bg text-danger' : 'bg-[#FEF9C3] text-[#92400E]'"
                        >
                            {{ tr(stockStatus(itemsById[line.item_id]) === 'out' ? 'Out of stock' : 'Low stock') }}
                        </span>
                        <span
                            class="inline-flex px-1.5 py-0.5 text-[10px] font-bold"
                            :class="itemsById[line.item_id]?.is_vatable ? 'bg-[#D9EDF7] text-[#245269]' : 'bg-[#EEEEEE] text-[#555555]'"
                        >
                            {{ itemsById[line.item_id]?.is_vatable ? tr('VAT {rate}%', { rate: effectiveVatRate }) : tr('Non taxable') }}
                        </span>
                        <span class="text-xs text-text-muted">
                            {{ withStockScope(tr('Stock')) }}: {{ formatQuantity(itemsById[line.item_id].current_stock) }} {{ itemsById[line.item_id].unit }}
                            <template v-if="line.item_unit_id">
                                (1 {{ itemsById[line.item_id].units.find((u) => u.id === line.item_unit_id)?.name }} =
                                {{ formatQuantity(itemsById[line.item_id].units.find((u) => u.id === line.item_unit_id)?.conversion_factor ?? 1) }}
                                {{ itemsById[line.item_id].unit }})
                            </template>
                        </span>
                    </p>
                    <p v-if="errors[`lines.${index}.item_id`]" class="mt-1 text-xs text-danger" :role="showLineErrors ? 'alert' : undefined">
                        {{ errors[`lines.${index}.item_id`] }}
                    </p>
                </div>
                <div>
                    <Select
                        v-if="itemsById[line.item_id]?.units?.length"
                        :model-value="line.item_unit_id"
                        :aria-label="tr('Unit for line {n}', { n: index + 1 })"
                        :options="unitOptionsFor(itemsById[line.item_id])"
                        @update:model-value="(v) => selectUnit(line, v)"
                    />
                    <span v-else class="block pt-2 text-xs text-text-muted">{{ itemsById[line.item_id]?.unit ?? '-' }}</span>
                </div>
                <!-- No min by default: a negative quantity is a valid in-bill
                     return/adjustment line (see SaleController::store()'s
                     validation comment). A document that cannot carry one
                     (a quotation) turns allowNegativeQuantity off. -->
                <div :data-line-field="`quantity-${index}`">
                    <Input
                        v-model="line.quantity"
                        :aria-label="tr('Quantity for line {n}', { n: index + 1 })"
                        :aria-invalid="showLineErrors && errors[`lines.${index}.quantity`] ? 'true' : undefined"
                        class="text-right"
                        type="number"
                        :min="allowNegativeQuantity ? undefined : 0"
                        step="0.0001"
                        placeholder="0"
                        required
                        @keydown.enter.prevent="onLineEnter(index, 'quantity')"
                    />
                    <p v-if="errors[`lines.${index}.quantity`]" class="mt-1 text-xs text-danger" :role="showLineErrors ? 'alert' : undefined">
                        {{ errors[`lines.${index}.quantity`] }}
                    </p>
                </div>
                <!-- Free / bonus units handed over with the line: they
                     move stock but are never priced, so the preview and
                     the bill total ignore them entirely (audit section 3
                     "Sales"). -->
                <div v-if="showLineExtras">
                    <Input
                        v-model="line.bonus_quantity"
                        type="number"
                        min="0"
                        step="0.0001"
                        placeholder="0"
                        :title="tr('Free units given with this line - moves stock, never billed')"
                    />
                    <p v-if="errors[`lines.${index}.bonus_quantity`]" class="mt-1 text-xs text-danger">
                        {{ errors[`lines.${index}.bonus_quantity`] }}
                    </p>
                </div>
                <!-- MRP / VAT-inclusive entry: typing the sticker price
                     fills Rate to the right with MRP / 1.13 for a vatable
                     line (applyLineMrp()). Browser-only - the server is
                     sent the rate, never the MRP. -->
                <div v-if="showLineExtras">
                    <!-- Explicit :model-value + @update:model-value rather
                         than v-model: the rate has to be recalculated from
                         the value the cashier just typed, and a plain
                         @input listener would fire before v-model had
                         written it back. -->
                    <Input
                        :model-value="line.mrp"
                        type="number"
                        min="0"
                        step="0.0001"
                        :placeholder="tr('Incl. VAT')"
                        :title="tr('VAT-inclusive price: fills Rate with MRP / (1 + VAT%)')"
                        @update:model-value="(v) => applyMrp(line, v)"
                    />
                </div>
                <div :data-line-field="`rate-${index}`">
                    <Input
                        v-model="line.rate"
                        :aria-label="tr('Rate for line {n}', { n: index + 1 })"
                        :aria-invalid="showLineErrors && errors[`lines.${index}.rate`] ? 'true' : undefined"
                        class="text-right"
                        type="number"
                        min="0"
                        step="0.0001"
                        placeholder="0.00"
                        required
                        @keydown.enter.prevent="onLineEnter(index, 'rate')"
                    />
                    <p v-if="errors[`lines.${index}.rate`]" class="mt-1 text-xs text-danger" :role="showLineErrors ? 'alert' : undefined">
                        {{ errors[`lines.${index}.rate`] }}
                    </p>
                </div>
                <div :data-line-field="`discount-${index}`">
                    <Input
                        v-model="line.discount"
                        :aria-label="tr('Discount for line {n}', { n: index + 1 })"
                        :aria-invalid="showLineErrors && errors[`lines.${index}.discount`] ? 'true' : undefined"
                        class="text-right"
                        type="number"
                        min="0"
                        step="0.01"
                        :max="line.discount_type === 'percentage' ? 100 : undefined"
                        :placeholder="line.discount_type === 'percentage' ? '%' : 'Rs'"
                        @keydown.enter.prevent="onLineEnter(index, 'discount')"
                    >
                        <template v-if="allowPercentDiscount" #addon>
                            <button
                                type="button"
                                class="flex h-9 w-9 shrink-0 items-center justify-center text-[10px] font-bold text-text-muted hover:text-primary"
                                :title="tr('Click to switch between % and Rs discount')"
                                :aria-label="tr('Discount type for line {n}: switch between percent and rupees', { n: index + 1 })"
                                @click="toggleLineDiscountType(index)"
                            >
                                {{ line.discount_type === 'percentage' ? '%' : 'Rs' }}
                            </button>
                        </template>
                    </Input>
                    <p v-if="showLineErrors && errors[`lines.${index}.discount`]" class="mt-1 text-xs text-danger" role="alert">
                        {{ errors[`lines.${index}.discount`] }}
                    </p>
                </div>
                <span class="block min-w-0 break-all pt-2 text-right text-[13px] font-semibold text-text-strong">
                    {{ lineTotal(index) === null ? '-' : formatMoney(lineTotal(index)) }}
                </span>
                <button
                    type="button"
                    class="mt-2 flex h-7 w-7 items-center justify-center text-text-muted transition-colors duration-150 hover:text-danger"
                    :aria-label="tr('Remove {item} (line {n}) from {doc}', { item: itemsById[line.item_id]?.name ?? 'item', n: index + 1, doc: documentLabel })"
                    :title="tr('Remove line {n}', { n: index + 1 })"
                    @click="$emit('remove', index)"
                >
                    <X class="h-3.5 w-3.5" />
                </button>
            </div>
        </div>
    </div>
</template>
