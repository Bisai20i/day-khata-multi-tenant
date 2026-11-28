<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Plus } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { formatQuantity } from '@/lib/money';
import { blankUnlinkedLine, isFilledUnlinkedLine, unlinkedBaseUnitLabel, unlinkedUnitOptions } from '@/lib/purchaseReturnUnlinked';

// "Add item" row of the unlinked purchase return - the same one-row entry
// panel as SaleCreateStagingRow / PurchaseCreateStagingRow, with the fields an
// unlinked return actually has (item, unit, quantity, rate; no discount, bonus
// or MRP). The shared staging rows cannot be reused: they always show a
// Discount field, which a return would silently drop. An item with no rate
// typed is valued at its weighted average cost by the server.
const props = defineProps({
    itemOptions: { type: Array, default: () => [] },
    itemsById: { type: Map, required: true },
});

const emit = defineEmits(['add', 'staging-dirty']);

const stagingLine = ref(blankUnlinkedLine());
const stagingLineEl = ref(null);
const stagingItemEl = ref(null);
const stagingQuantityEl = ref(null);

const stagingItem = computed(() => props.itemsById.get(stagingLine.value.item_id) ?? null);

// Something typed here but not added yet: the form asks before Cancel throws it
// away, and a note below the row says the line is not on the return.
const isDirty = computed(
    () => !!stagingLine.value.item_id || stagingLine.value.quantity !== '' || stagingLine.value.rate !== '',
);

watch(isDirty, (dirty) => emit('staging-dirty', dirty));

function focusStagingField(el) {
    nextTick(() => el.value?.querySelector('input')?.focus());
}

/** Picking a different item invalidates the unit chosen for the old one. */
function selectStagingItem(itemId) {
    stagingLine.value.item_id = itemId;
    stagingLine.value.item_unit_id = null;
    focusStagingField(stagingQuantityEl);
}

const hasUnitSelect = computed(() => !!stagingItem.value?.units?.length);

/** Item + a non-zero quantity is enough to commit a line; the rate may stay blank. */
const canAddStagingLine = computed(() => isFilledUnlinkedLine(stagingLine.value));

function addStagingLine() {
    if (!canAddStagingLine.value) {
        focusStagingField(stagingLine.value.item_id ? stagingQuantityEl : stagingItemEl);
        return;
    }

    emit('add', { ...stagingLine.value });
    stagingLine.value = blankUnlinkedLine();
    focusStagingField(stagingItemEl);
}

// Enter advances Quantity -> Rate and then commits the line; it never submits
// the whole return (same as the other staging rows).
function onStagingEnter(field) {
    if (field === 'quantity') {
        stagingLineEl.value?.querySelector('[data-staging-field="rate"] input')?.focus();
        return;
    }

    addStagingLine();
}
</script>

<template>
    <div>
        <div class="-mx-1 overflow-x-auto px-1 pb-1">
            <div ref="stagingLineEl" class="grid min-w-[720px] grid-cols-[2.2fr_1fr_0.8fr_1fr_1.2fr] items-end gap-3">
                <div ref="stagingItemEl">
                    <Label for="purchase-return-staging-item" class="mb-1">Item</Label>
                    <!-- Enter with nothing highlighted must not submit the return; with an
                         option highlighted reka picks it and stops the event before here. -->
                    <div @keydown.enter.prevent>
                        <Combobox
                            id="purchase-return-staging-item"
                            :model-value="stagingLine.item_id"
                            :options="itemOptions"
                            placeholder="Search item"
                            @update:model-value="selectStagingItem"
                        />
                    </div>
                </div>
                <div>
                    <Label :for="hasUnitSelect ? 'purchase-return-staging-unit' : undefined" class="mb-1">Unit</Label>
                    <Select
                        v-if="hasUnitSelect"
                        id="purchase-return-staging-unit"
                        :model-value="stagingLine.item_unit_id"
                        :options="unlinkedUnitOptions(stagingItem)"
                        :placeholder="unlinkedBaseUnitLabel(stagingItem)"
                        @update:model-value="(v) => (stagingLine.item_unit_id = v)"
                    />
                    <span v-else class="block h-9 pt-2 text-xs text-text-muted">{{ stagingItem?.unit ?? '-' }}</span>
                </div>
                <div ref="stagingQuantityEl" data-staging-field="quantity">
                    <Label for="purchase-return-staging-quantity" class="mb-1">Quantity</Label>
                    <Input
                        id="purchase-return-staging-quantity"
                        v-model="stagingLine.quantity"
                        type="number"
                        min="0"
                        step="0.0001"
                        placeholder="0"
                        @keydown.enter.prevent="onStagingEnter('quantity')"
                    />
                </div>
                <div data-staging-field="rate">
                    <Label for="purchase-return-staging-rate" class="mb-1">Rate</Label>
                    <Input
                        id="purchase-return-staging-rate"
                        v-model="stagingLine.rate"
                        type="number"
                        min="0"
                        step="0.0001"
                        placeholder="Average cost"
                        @keydown.enter.prevent="onStagingEnter('rate')"
                    />
                </div>
                <div class="flex items-end">
                    <Button variant="primary" tone="purple" type="button" :disabled="!canAddStagingLine" @click="addStagingLine">
                        <Plus class="h-3.5 w-3.5" /> Add item
                    </Button>
                </div>
            </div>
        </div>

        <div v-if="stagingLine.item_unit_id" class="mt-3 flex items-center gap-2">
            <span class="text-xs text-text-muted">
                (1 {{ stagingItem.units.find((u) => u.id === stagingLine.item_unit_id)?.name }} =
                {{ formatQuantity(stagingItem.units.find((u) => u.id === stagingLine.item_unit_id)?.conversion_factor ?? 1) }}
                {{ stagingItem.unit }})
            </span>
        </div>

        <p v-if="isDirty" class="mt-3 bg-warning-bg px-3 py-2 text-xs text-warning-text" role="status">
            An item is typed but not added yet. Press "Add item" to put it on the return.
        </p>
    </div>
</template>
