<script setup>
import { ref } from 'vue';
import { X } from '@lucide/vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import { formatMoney } from '@/lib/money';
import { unlinkedBaseUnitLabel, unlinkedLineHint, unlinkedUnitOptions } from '@/lib/purchaseReturnUnlinked';

// The lines already committed to an unlinked purchase return - same layout as
// PurchaseCreateLinesTable / SaleCreateLinesTable, with the columns a return
// has. `lines` and `errors` are the parent form's own, edited in place.
// `lineValues` maps a line's index to the server-quoted value of that line
// (the browser cannot price an average-cost line), absent until quoted.
defineProps({
    lines: { type: Array, default: () => [] },
    errors: { type: Object, default: () => ({}) },
    itemOptions: { type: Array, default: () => [] },
    itemsById: { type: Map, required: true },
    lineValues: { type: Object, default: () => ({}) },
});

defineEmits(['remove']);

/** Picking a different item invalidates the unit chosen for the old one. */
function selectItem(line, itemId) {
    line.item_id = itemId;
    line.item_unit_id = null;
}

const LINE_GRID_COLUMNS = '1fr 140px 100px 110px 120px 28px';

// Enter advances Quantity -> Rate and never submits the return.
const linesEl = ref(null);

function onLineEnter(index, field) {
    if (field !== 'quantity') {
        return;
    }

    const target = linesEl.value?.querySelector(`[data-line-field="rate-${index}"] input`);
    target?.focus();
    target?.select?.();
}
</script>

<template>
    <div>
        <div class="my-4 border-t border-border" />

        <div class="mb-3 flex items-center gap-1.5">
            <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">On this return</span>
            <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ lines.length }}</span>
        </div>

        <p v-if="lines.length === 0" class="py-6 text-center text-sm text-text-faint">
            No items yet. Search an item above, enter the quantity (and a rate, or leave it blank for the average cost), then press "Add item" (or Enter) to put it on the return.
        </p>

        <div v-else ref="linesEl" class="-mx-1 overflow-x-auto px-1 pb-1">
            <div class="min-w-[720px]">
                <div
                    class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase"
                    :style="{ gridTemplateColumns: LINE_GRID_COLUMNS }"
                >
                    <span>Item</span>
                    <span>Unit</span>
                    <span class="text-right">Qty</span>
                    <span class="text-right">Rate</span>
                    <span class="text-right">Line value</span>
                    <span class="sr-only">Remove</span>
                </div>

                <div
                    v-for="(line, index) in lines"
                    :key="index"
                    class="mb-2 grid items-start gap-2"
                    :style="{ gridTemplateColumns: LINE_GRID_COLUMNS }"
                >
                    <div>
                        <!-- Enter with nothing highlighted must not submit the return. -->
                        <div @keydown.enter.prevent>
                            <Combobox
                                :model-value="line.item_id"
                                :options="itemOptions"
                                placeholder="Select item"
                                :aria-label="`Item for line ${index + 1}`"
                                @update:model-value="(v) => selectItem(line, v)"
                            />
                        </div>
                        <p v-if="errors[`lines.${index}.item_id`]" class="mt-1 text-xs text-danger" role="alert">{{ errors[`lines.${index}.item_id`] }}</p>
                        <p v-if="errors[`lines.${index}.item_unit_id`]" class="mt-1 text-xs text-danger" role="alert">{{ errors[`lines.${index}.item_unit_id`] }}</p>
                    </div>
                    <div>
                        <Select
                            v-if="itemsById.get(line.item_id)?.units?.length"
                            :model-value="line.item_unit_id"
                            :options="unlinkedUnitOptions(itemsById.get(line.item_id))"
                            :placeholder="unlinkedBaseUnitLabel(itemsById.get(line.item_id))"
                            :aria-label="`Unit for line ${index + 1}`"
                            @update:model-value="(v) => (line.item_unit_id = v)"
                        />
                        <span v-else class="block pt-2 text-xs text-text-muted">{{ itemsById.get(line.item_id)?.unit ?? '-' }}</span>
                    </div>
                    <div :data-line-field="`quantity-${index}`">
                        <Input
                            v-model="line.quantity"
                            class="text-right"
                            :class="unlinkedLineHint(line) ? '!border-danger' : ''"
                            type="number"
                            min="0"
                            step="0.0001"
                            placeholder="0"
                            :aria-label="`Quantity to return, line ${index + 1}`"
                            :aria-invalid="unlinkedLineHint(line) ? 'true' : undefined"
                            :aria-describedby="unlinkedLineHint(line) ? `purchase-return-line-hint-${index}` : undefined"
                            @keydown.enter.prevent="onLineEnter(index, 'quantity')"
                        />
                        <p v-if="unlinkedLineHint(line)" :id="`purchase-return-line-hint-${index}`" class="mt-1 text-xs text-danger">{{ unlinkedLineHint(line) }}</p>
                        <p v-if="errors[`lines.${index}.quantity`]" class="mt-1 text-xs text-danger" role="alert">{{ errors[`lines.${index}.quantity`] }}</p>
                    </div>
                    <div :data-line-field="`rate-${index}`">
                        <Input
                            v-model="line.rate"
                            class="text-right"
                            type="number"
                            min="0"
                            step="0.0001"
                            placeholder="Average cost"
                            :aria-label="`Rate, line ${index + 1}`"
                            @keydown.enter.prevent
                        />
                        <p v-if="errors[`lines.${index}.rate`]" class="mt-1 text-xs text-danger" role="alert">{{ errors[`lines.${index}.rate`] }}</p>
                    </div>
                    <span class="block pt-2 text-right text-[13px] font-semibold text-text-strong">
                        {{ lineValues[index] ? formatMoney(lineValues[index]) : '-' }}
                    </span>
                    <button
                        type="button"
                        class="mt-2 flex h-7 w-7 items-center justify-center text-text-muted transition-colors duration-150 hover:text-danger"
                        :aria-label="`Remove ${itemsById.get(line.item_id)?.name ?? 'item'} (line ${index + 1}) from return`"
                        :title="`Remove line ${index + 1}`"
                        @click="$emit('remove', index)"
                    >
                        <X class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
