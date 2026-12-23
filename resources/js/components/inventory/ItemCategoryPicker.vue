<script setup>
import { nextTick, ref } from 'vue';
import { Plus } from '@lucide/vue';
import Combobox from '@/components/ui/Combobox.vue';
import QuickAddModal from '@/components/ui/QuickAddModal.vue';
import { usePermissions } from '@/composables/usePermissions';
import { findCreatedByName } from '@/lib/formModal';

/**
 * Category select of the "New item" popup on the sales and purchase bills,
 * with a "+ New" shortcut that creates a category without leaving the popup.
 *
 * QuickAddModal posts with `quick_add` and preserveState, so the page (with
 * the unsaved bill and the typed item inside it) stays mounted while its
 * `itemCategories` prop reloads; the new one is then picked by name.
 *
 * The modal is rendered here, inside the item popup, so that its portal mounts
 * after that popup's and stacks above it; Escape closes only the top one.
 */
const props = defineProps({
    modelValue: { type: [Number, String], default: null },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Select category' },
    buttonLabel: { type: String, default: 'New' },
    buttonTitle: { type: String, default: 'Add a new category' },
    modalTitle: { type: String, default: 'New category' },
    namePlaceholder: { type: String, default: 'e.g. Beverages' },
});

const emit = defineEmits(['update:modelValue']);

const { can } = usePermissions();
const adding = ref(false);

async function selectCreated(name) {
    // The reloaded options reach this component on the next tick.
    await nextTick();
    const match = findCreatedByName(
        props.options.map((option) => ({ id: option.value, name: option.label })),
        name,
    );
    if (match) emit('update:modelValue', match.id);
}
</script>

<template>
    <div>
        <Combobox
            :model-value="modelValue"
            :options="options"
            :placeholder="placeholder"
            @update:model-value="(value) => emit('update:modelValue', value)"
        >
            <template v-if="can('item_categories.manage')" #addon>
                <button
                    type="button"
                    class="flex items-center gap-1 text-[12px] font-bold text-text-muted hover:text-primary"
                    :title="buttonTitle"
                    :aria-label="buttonTitle"
                    @click="adding = true"
                >
                    <Plus class="h-3.5 w-3.5" />
                    {{ buttonLabel }}
                </button>
            </template>
        </Combobox>

        <QuickAddModal
            v-if="can('item_categories.manage')"
            v-model:open="adding"
            :title="modalTitle"
            url="/item-categories"
            :placeholder="namePlaceholder"
            @created="selectCreated"
        />
    </div>
</template>
