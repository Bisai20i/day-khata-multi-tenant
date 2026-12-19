<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Plus } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import { formatQuantity } from '@/lib/money';
import { emptyLine, toggleDiscountTypeOn, unitOptionsFor } from '@/lib/saleCreate';
import { usePermissions } from '@/composables/usePermissions';
import { fillLabel } from '@/lib/salesEntryLabels';

// --- Add item: staging panel -----------------------------------------------
// One row of entry fields, separate from the lines already committed to the
// bill (the redesign's step 2/step 3 split). selectItem/selectUnit/applyMrp
// are the generic line actions from useSaleCreateItems(), so the staging line
// reuses them exactly as the committed rows do.
const props = defineProps({
    // Translator for the fixed wording; the sales entry screens pass theirs.
    tr: { type: Function, default: fillLabel },
    itemOptions: { type: Array, default: () => [] },
    itemsById: { type: Object, default: () => ({}) },
    showLineExtras: { type: Boolean, default: false },
    selectItem: { type: Function, required: true },
    selectUnit: { type: Function, required: true },
    applyMrp: { type: Function, required: true },
    // False for documents that only store a flat rupee line discount
    // (quotations): hides the %/Rs switch so a percentage can never be typed.
    allowPercentDiscount: { type: Boolean, default: true },
    // False for documents that cannot carry a negative quantity (quotations).
    allowNegativeQuantity: { type: Boolean, default: true },
    // False where the "+" quick-add item modal is not wired up.
    allowAddItem: { type: Boolean, default: true },
    // Opt-in (quotations): scroll the entry row sideways on a narrow screen
    // instead of letting it overflow. Off by default so the sale's markup and
    // focus rings are untouched.
    scrollable: { type: Boolean, default: false },
    // Opt-in (quotations): Enter in the item search with nothing highlighted
    // must not submit the whole form. A highlighted option is still selected
    // (reka handles and stops that Enter itself).
    blockEnterSubmit: { type: Boolean, default: false },
});

// 'dirty-change' (boolean) is only listened to by documents that warn about an
// unadded item (quotations); the sale ignores it.
const emit = defineEmits(['add', 'add-item', 'dirty-change']);

const { can } = usePermissions();

const stagingLine = ref(emptyLine());
const stagingLineEl = ref(null);
const stagingItemEl = ref(null);
const stagingQuantityEl = ref(null);

const stagingItem = computed(() => props.itemsById[stagingLine.value.item_id] ?? null);

function focusStagingField(el) {
    nextTick(() => el.value?.querySelector('input')?.focus());
}

function selectStagingItem(itemId) {
    props.selectItem(stagingLine.value, itemId);
    focusStagingField(stagingQuantityEl);
}

function selectStagingUnit(unitId) {
    props.selectUnit(stagingLine.value, unitId);
}

function applyStagingMrp(mrp) {
    props.applyMrp(stagingLine.value, mrp);
}

function toggleStagingDiscountType() {
    toggleDiscountTypeOn(stagingLine.value);
}

/** True while an item or quantity is typed but not yet added to the document. */
const isStagingDirty = computed(() => !!stagingLine.value.item_id || stagingLine.value.quantity !== '');
watch(isStagingDirty, (dirty) => emit('dirty-change', dirty));
// Leaving with an item still typed must not leave the parent believing it is.
onBeforeUnmount(() => emit('dirty-change', false));

/** Stops Enter in the item search box submitting the form (opt-in). */
function onItemEnter(event) {
    if (props.blockEnterSubmit && event.target?.tagName === 'INPUT') {
        event.preventDefault();
    }
}

/** Item + quantity is enough to commit a line; everything else can stay blank. */
const canAddStagingLine = computed(() => !!stagingLine.value.item_id && stagingLine.value.quantity !== '');

function addStagingLine() {
    if (!canAddStagingLine.value) {
        focusStagingField(stagingLine.value.item_id ? stagingQuantityEl : stagingItemEl);
        return;
    }

    emit('add', { ...stagingLine.value });
    stagingLine.value = emptyLine();
    focusStagingField(stagingItemEl);
}

// --- Enter key: advance, never submit --------------------------------------
// Legacy adds the next line on Enter; here Enter submitted the whole bill from
// the Qty field (audit P1 "Workflow"). On the staging panel, Enter walks
// Qty -> Rate -> Discount and then commits the line (addStagingLine()) -
// mirrors legacy's "Enter adds to basket" and the barcode-scan flow in Pos.vue.
const STAGING_FIELDS = ['quantity', 'rate', 'discount'];

function onStagingEnter(field) {
    const position = STAGING_FIELDS.indexOf(field);

    if (position < STAGING_FIELDS.length - 1) {
        stagingLineEl.value?.querySelector(`[data-staging-field="${STAGING_FIELDS[position + 1]}"] input`)?.focus();
        return;
    }

    addStagingLine();
}

function stage(itemId, unitId = '') {
    props.selectItem(stagingLine.value, itemId);
    if (unitId !== '' && unitId !== null) {
        props.selectUnit(stagingLine.value, unitId);
    }
    focusStagingField(stagingQuantityEl);
}

/** Puts the cursor back in the Item search (used after "Add another" resets the form). */
function focusItem() {
    focusStagingField(stagingItemEl);
}

/** Drops a half-typed line (used after "Add another" resets the form). */
function reset() {
    stagingLine.value = emptyLine();
}

defineExpose({ stage, focusItem, reset });
</script>

<template>
    <div :class="scrollable ? '-m-1 overflow-x-auto p-1' : undefined">
        <div ref="stagingLineEl" class="grid grid-cols-[2.2fr_1fr_0.8fr_1fr_1.2fr] items-end gap-3" :class="scrollable ? 'min-w-[44rem]' : undefined">
            <div ref="stagingItemEl" @keydown.enter="onItemEnter">
                <Label class="mb-1">{{ tr('Item or scan barcode') }}</Label>
                <Combobox
                    :model-value="stagingLine.item_id"
                    :options="itemOptions"
                    :placeholder="tr('Search or scan barcode')"
                    @update:model-value="selectStagingItem"
                >
                    <template v-if="allowAddItem && can('items.create')" #addon>
                        <button
                            type="button"
                            class="flex items-center justify-center text-text-muted hover:text-primary"
                            :aria-label="tr('Add new item')"
                            :title="tr('Add new item')"
                            @click="emit('add-item')"
                        >
                            <Plus class="h-3.5 w-3.5" />
                        </button>
                    </template>
                </Combobox>
            </div>
            <div>
                <Label class="mb-1">{{ tr('Unit') }}</Label>
                <Select
                    v-if="stagingItem?.units?.length"
                    :model-value="stagingLine.item_unit_id"
                    :options="unitOptionsFor(stagingItem)"
                    @update:model-value="selectStagingUnit"
                />
                <span v-else class="block h-9 pt-2 text-xs text-text-muted">{{ stagingItem?.unit ?? '-' }}</span>
            </div>
            <div ref="stagingQuantityEl" data-staging-field="quantity">
                <Label class="mb-1">{{ tr('Quantity') }}</Label>
                <Input
                    v-model="stagingLine.quantity"
                    type="number"
                    :min="allowNegativeQuantity ? undefined : 0"
                    step="0.0001"
                    placeholder="0"
                    @keydown.enter.prevent="onStagingEnter('quantity')"
                />
            </div>
            <div data-staging-field="rate">
                <Label class="mb-1">{{ tr('Rate') }}</Label>
                <Input
                    v-model="stagingLine.rate"
                    type="number"
                    min="0"
                    step="0.0001"
                    placeholder="0.00"
                    @keydown.enter.prevent="onStagingEnter('rate')"
                />
            </div>
            <div class="flex items-end gap-2">
                <div data-staging-field="discount" class="flex-1">
                    <Label class="mb-1">{{ tr('Discount') }}</Label>
                    <Input
                        v-model="stagingLine.discount"
                        type="number"
                        min="0"
                        step="0.01"
                        :max="stagingLine.discount_type === 'percentage' ? 100 : undefined"
                        :placeholder="stagingLine.discount_type === 'percentage' ? '%' : 'Rs'"
                        @keydown.enter.prevent="onStagingEnter('discount')"
                    >
                        <template v-if="allowPercentDiscount" #addon>
                            <button
                                type="button"
                                class="flex h-9 w-9 shrink-0 items-center justify-center text-[10px] font-bold text-text-muted hover:text-primary"
                                :title="tr('Click to switch between % and Rs discount')"
                                :aria-label="tr('Discount type: switch between percent and rupees')"
                                @click="toggleStagingDiscountType"
                            >
                                {{ stagingLine.discount_type === 'percentage' ? '%' : 'Rs' }}
                            </button>
                        </template>
                    </Input>
                </div>
                <Button variant="primary" tone="purple" type="button" :disabled="!canAddStagingLine" @click="addStagingLine">
                    <Plus class="h-3.5 w-3.5" /> {{ tr('Add item') }}
                </Button>
            </div>
        </div>

        <Transition name="extras">
            <div v-if="showLineExtras" class="mt-3 grid grid-cols-2 gap-3 sm:[grid-template-columns:2.2fr_1fr_0.8fr_1fr_1.2fr]" :class="scrollable ? 'min-w-[44rem]' : undefined">
                <div class="sm:col-start-3">
                    <Label class="mb-1">{{ tr('Bonus') }}</Label>
                    <Input
                        v-model="stagingLine.bonus_quantity"
                        type="number"
                        min="0"
                        step="0.0001"
                        placeholder="0"
                        :title="tr('Free units given with this line - moves stock, never billed')"
                    />
                </div>
                <div class="sm:col-start-4">
                    <Label class="mb-1">{{ tr('MRP') }}</Label>
                    <Input
                        :model-value="stagingLine.mrp"
                        type="number"
                        min="0"
                        step="0.0001"
                        :placeholder="tr('Incl. VAT')"
                        :title="tr('VAT-inclusive price: fills Rate with MRP / (1 + VAT%)')"
                        @update:model-value="applyStagingMrp"
                    />
                </div>
            </div>
        </Transition>

        <!-- Stock now shows directly beside the item name in the search
             dropdown (see itemOptions' `meta`), so this only needs to
             surface the unit conversion once a non-base unit is picked. -->
        <div v-if="stagingLine.item_unit_id" class="mt-3 flex items-center gap-2">
            <span class="text-xs text-text-muted">
                (1 {{ stagingItem.units.find((u) => u.id === stagingLine.item_unit_id)?.name }} =
                {{ formatQuantity(stagingItem.units.find((u) => u.id === stagingLine.item_unit_id)?.conversion_factor ?? 1) }}
                {{ stagingItem.unit }})
            </span>
        </div>
    </div>
</template>

<style scoped>
/* Bonus/MRP staging row pops in/out via v-if; without this it would snap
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
