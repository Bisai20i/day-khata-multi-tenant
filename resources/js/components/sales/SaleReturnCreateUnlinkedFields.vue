<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Plus, X } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Select from '@/components/ui/Select.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney } from '@/lib/money';
import { isUnlinkedLineComplete, missingUnlinkedLineParts } from '@/composables/useSaleReturnCreateUnlinked';

// Items of a return without a bill: the same staging row + "On this return"
// table look as the sale form (SaleCreateStagingRow / SaleCreateLinesTable),
// minus the line discount, which a return has no use for. The lines name an
// item and a rate directly and are taxed at the company VAT rate, exactly like
// a fresh sale of the same goods (SalesReturn::postUnlinked()).
const props = defineProps({
    itemOptions: { type: Array, default: () => [] },
    unlinkedLines: { type: Array, required: true },
    unlinkedTotals: { type: Object, default: null },
    unitOptionsFor: { type: Function, required: true },
    unitLabelFor: { type: Function, required: true },
    // Server errors per row of `unlinkedLines`: an array of message arrays.
    lineErrors: { type: Array, default: () => [] },
});

const emit = defineEmits(['add-line', 'remove-line', 'item-picked', 'staging-dirty']);

const GRID_COLUMNS = '1fr 110px 90px 90px 120px 110px 28px';

function blankStagingLine() {
    return { item_id: null, item_unit_id: null, quantity: '', bonus_quantity: '', rate: '' };
}

const stagingLine = ref(blankStagingLine());
const stagingEl = ref(null);
const stagingItemEl = ref(null);
const linesEl = ref(null);

/** A line needs an item, a quantity and a rate: a rate-less one would be dropped from the payload. */
const canAddStagingLine = computed(() => isUnlinkedLineComplete(stagingLine.value));

/** Something is typed or picked in the staging row but not on the return yet. */
const stagingDirty = computed(
    () =>
        !!stagingLine.value.item_id ||
        ['quantity', 'bonus_quantity', 'rate'].some((field) => String(stagingLine.value[field] ?? '').trim() !== ''),
);

watch(stagingDirty, (dirty) => emit('staging-dirty', dirty), { immediate: true });
onBeforeUnmount(() => emit('staging-dirty', false));

/**
 * Enter inside a combobox's text box with no highlighted option must not
 * submit the whole return. Reka stops the event itself when it picks a
 * highlighted option, so only the leftover Enter reaches this handler.
 */
function blockEnterSubmit(event) {
    if (event.target?.tagName === 'INPUT') {
        event.preventDefault();
    }
}

function focusField(root, field) {
    nextTick(() => root.value?.querySelector(`[data-field="${field}"] input`)?.focus());
}

function pickStagingItem(itemId) {
    emit('item-picked', stagingLine.value, itemId);
    focusField(stagingEl, 'quantity');
}

function addStagingLine() {
    if (!canAddStagingLine.value) {
        if (stagingLine.value.item_id) {
            focusField(stagingEl, 'quantity');
        } else {
            nextTick(() => stagingItemEl.value?.querySelector('input')?.focus());
        }

        return;
    }

    emit('add-line', { ...stagingLine.value });
    stagingLine.value = blankStagingLine();
    nextTick(() => stagingItemEl.value?.querySelector('input')?.focus());
}

// Enter walks Qty -> Bonus -> Rate and then commits the line; it never
// submits the return.
const STAGING_FIELDS = ['quantity', 'bonus_quantity', 'rate'];

function onStagingEnter(field) {
    const position = STAGING_FIELDS.indexOf(field);

    if (position < STAGING_FIELDS.length - 1) {
        focusField(stagingEl, STAGING_FIELDS[position + 1]);

        return;
    }

    addStagingLine();
}

const LINE_FIELDS = ['quantity', 'bonus_quantity', 'rate'];

function onLineEnter(index, field) {
    const position = LINE_FIELDS.indexOf(field);

    if (position < LINE_FIELDS.length - 1) {
        const target = linesEl.value?.querySelector(`[data-line-field="${LINE_FIELDS[position + 1]}-${index}"] input`);
        target?.focus();
        target?.select?.();
    }
}

/**
 * Each line's own amount, from the preview that is already computed for the
 * whole return. The preview only holds complete lines (item, quantity and
 * rate, same test as the payload), so the n-th complete line gets the n-th
 * row; an incomplete line shows a dash.
 */
const lineAmounts = computed(() => {
    const rows = props.unlinkedTotals?.lines;
    let next = 0;

    return props.unlinkedLines.map((line) => {
        if (!isUnlinkedLineComplete(line)) {
            return null;
        }

        const row = rows?.[next];
        next += 1;

        return row?.line_total ?? null;
    });
});

/** Row-level hint for a line the preview and payload would silently drop. */
function incompleteHint(line) {
    if (isUnlinkedLineComplete(line)) {
        return null;
    }

    const missing = missingUnlinkedLineParts(line);
    const list = missing.length > 1 ? `${missing.slice(0, -1).join(', ')} and ${missing.at(-1)}` : missing[0];

    return `Add ${list} to include this line, or remove it.`;
}

const noteId = (index) => `sales-return-line-${index}-note`;
const hasNote = (index) => !isUnlinkedLineComplete(props.unlinkedLines[index]) || (props.lineErrors[index] ?? []).length > 0;
const noteIdFor = (index) => (hasNote(index) ? noteId(index) : undefined);
const isBlank = (line, field) => String(line[field] ?? '').trim() === '';
</script>

<template>
    <Card variant="panel" title="Items" class="!p-4">
        <!-- Scrolls sideways on a phone instead of squeezing the columns. -->
        <div class="-m-1 overflow-x-auto p-1">
            <div ref="stagingEl" class="grid min-w-[680px] grid-cols-[2.2fr_1fr_0.8fr_0.8fr_1fr_auto] items-end gap-3">
                <div ref="stagingItemEl" @keydown.enter="blockEnterSubmit">
                    <Label for="sales-return-staging-item" class="mb-1">Item</Label>
                    <Combobox
                        id="sales-return-staging-item"
                        :model-value="stagingLine.item_id"
                        :options="itemOptions"
                        placeholder="Search item"
                        @update:model-value="pickStagingItem"
                    />
                </div>
                <div>
                    <Label v-if="unitOptionsFor(stagingLine).length" for="sales-return-staging-unit" class="mb-1">Unit</Label>
                    <span v-else class="mb-1 block text-xs font-semibold text-text-muted">Unit</span>
                    <Select
                        v-if="unitOptionsFor(stagingLine).length"
                        id="sales-return-staging-unit"
                        :model-value="stagingLine.item_unit_id"
                        :options="unitOptionsFor(stagingLine)"
                        @update:model-value="(value) => (stagingLine.item_unit_id = value)"
                    />
                    <span v-else class="block h-9 pt-2 text-xs text-text-muted">{{ unitLabelFor(stagingLine) }}</span>
                </div>
                <div data-field="quantity">
                    <Label for="sales-return-staging-quantity" class="mb-1">Quantity</Label>
                    <Input
                        id="sales-return-staging-quantity"
                        v-model="stagingLine.quantity"
                        type="text"
                        inputmode="decimal"
                        placeholder="0"
                        @keydown.enter.prevent="onStagingEnter('quantity')"
                    />
                </div>
                <div data-field="bonus_quantity">
                    <Label for="sales-return-staging-bonus" class="mb-1">Bonus qty</Label>
                    <Input
                        id="sales-return-staging-bonus"
                        v-model="stagingLine.bonus_quantity"
                        type="text"
                        inputmode="decimal"
                        placeholder="0"
                        title="Free units that came back with the goods - they restock and credit nothing"
                        @keydown.enter.prevent="onStagingEnter('bonus_quantity')"
                    />
                </div>
                <div data-field="rate">
                    <Label for="sales-return-staging-rate" class="mb-1">Rate</Label>
                    <Input
                        id="sales-return-staging-rate"
                        v-model="stagingLine.rate"
                        type="text"
                        inputmode="decimal"
                        placeholder="0.00"
                        @keydown.enter.prevent="onStagingEnter('rate')"
                    />
                </div>
                <Button variant="primary" tone="purple" type="button" :disabled="!canAddStagingLine" @click="addStagingLine">
                    <Plus class="h-3.5 w-3.5" /> Add item
                </Button>
            </div>
        </div>

        <p
            v-if="stagingDirty"
            class="mt-2 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-xs text-warning-text"
            role="status"
        >
            An item is typed but not added yet. Press "Add item", or it will not be on this return.
        </p>

        <div class="my-4 border-t border-border" />

        <div class="mb-3 flex items-center gap-1.5">
            <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">On this return</span>
            <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ unlinkedLines.length }}</span>
        </div>

        <p v-if="unlinkedLines.length === 0" class="py-6 text-center text-sm text-text-faint">
            No items yet. Pick an item above, enter quantity and rate, then press "Add item" (or Enter) to put it on the return.
        </p>

        <div v-else class="-mx-1 overflow-x-auto px-1">
            <div ref="linesEl" class="min-w-[720px]">
                <div class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :style="{ gridTemplateColumns: GRID_COLUMNS }">
                    <span>Item</span>
                    <span>Unit</span>
                    <span class="text-right">Qty</span>
                    <span class="text-right">Bonus qty</span>
                    <span class="text-right">Rate</span>
                    <span class="text-right">Amount</span>
                    <span class="sr-only">Remove</span>
                </div>

                <div v-for="(line, index) in unlinkedLines" :key="index" class="mb-2">
                    <div class="grid items-start gap-2" :style="{ gridTemplateColumns: GRID_COLUMNS }">
                        <div @keydown.enter="blockEnterSubmit">
                            <Combobox
                                :id="`sales-return-line-${index}-item`"
                                :model-value="line.item_id"
                                :options="itemOptions"
                                placeholder="Select item"
                                :aria-label="`Item for line ${index + 1}`"
                                @update:model-value="(value) => $emit('item-picked', line, value)"
                            />
                        </div>
                        <div>
                            <Select
                                v-if="unitOptionsFor(line).length"
                                :model-value="line.item_unit_id"
                                :options="unitOptionsFor(line)"
                                :aria-label="`Unit for line ${index + 1}`"
                                @update:model-value="(value) => (line.item_unit_id = value)"
                            />
                            <span v-else class="block pt-2 text-xs text-text-muted">{{ unitLabelFor(line) }}</span>
                        </div>
                        <div :data-line-field="`quantity-${index}`">
                            <Input
                                v-model="line.quantity"
                                class="text-right"
                                type="text"
                                inputmode="decimal"
                                placeholder="0"
                                :aria-label="`Quantity for line ${index + 1}`"
                                :aria-invalid="isBlank(line, 'quantity') ? 'true' : undefined"
                                :aria-describedby="noteIdFor(index)"
                                @keydown.enter.prevent="onLineEnter(index, 'quantity')"
                            />
                        </div>
                        <div :data-line-field="`bonus_quantity-${index}`">
                            <Input
                                v-model="line.bonus_quantity"
                                class="text-right"
                                type="text"
                                inputmode="decimal"
                                placeholder="0"
                                :aria-label="`Bonus quantity for line ${index + 1}`"
                                :aria-describedby="noteIdFor(index)"
                                @keydown.enter.prevent="onLineEnter(index, 'bonus_quantity')"
                            />
                        </div>
                        <div :data-line-field="`rate-${index}`">
                            <Input
                                v-model="line.rate"
                                class="text-right"
                                type="text"
                                inputmode="decimal"
                                placeholder="0.00"
                                :aria-label="`Rate for line ${index + 1}`"
                                :aria-invalid="isBlank(line, 'rate') ? 'true' : undefined"
                                :aria-describedby="noteIdFor(index)"
                                @keydown.enter.prevent="onLineEnter(index, 'rate')"
                            />
                        </div>
                        <span class="block pt-2 text-right text-[13px] font-semibold text-text-strong">
                            {{ lineAmounts[index] === null ? '-' : formatMoney(lineAmounts[index]) }}
                        </span>
                        <button
                            type="button"
                            class="mt-2 flex h-7 w-7 items-center justify-center text-text-muted transition-colors duration-150 hover:text-danger"
                            :aria-label="`Remove line ${index + 1} from return`"
                            :title="`Remove line ${index + 1}`"
                            @click="$emit('remove-line', index)"
                        >
                            <X class="h-3.5 w-3.5" />
                        </button>
                    </div>
                    <div v-if="hasNote(index)" :id="noteId(index)" class="mt-1 text-xs text-danger" role="alert">
                        <p v-if="incompleteHint(line)">{{ incompleteHint(line) }}</p>
                        <p v-for="message in lineErrors[index] ?? []" :key="message" data-server-error>{{ message }}</p>
                    </div>
                </div>
            </div>
        </div>

        <p v-if="unlinkedTotals?.error" class="mt-2 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
            {{ unlinkedTotals.error }}
        </p>
    </Card>
</template>
