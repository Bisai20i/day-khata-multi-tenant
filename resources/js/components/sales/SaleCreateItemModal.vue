<script setup>
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';
import ItemCategoryPicker from '@/components/inventory/ItemCategoryPicker.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
defineProps({
    open: { type: Boolean, default: false },
    itemForm: { type: Object, required: true },
    itemCategoryOptions: { type: Array, default: () => [] },
});

defineEmits(['close', 'submit']);
</script>

<template>
    <!-- Quick "+ New item" -->
    <Modal :open="open" :title="t('New item')" size="compact" @update:open="(v) => (v ? null : $emit('close'))">
        <form class="flex flex-col gap-4" @submit.prevent="$emit('submit')">
            <div>
                <Label class="mb-1">{{ t('Name') }} <span class="text-danger">*</span></Label>
                <Input v-model="itemForm.name" type="text" :placeholder="t('e.g. Coke 500ml')" required />
                <p v-if="itemForm.errors.name" class="mt-1 text-sm text-danger">{{ itemForm.errors.name }}</p>
            </div>
            <div>
                <Label class="mb-1">{{ t('Category') }} <span class="text-danger">*</span></Label>
                <ItemCategoryPicker
                    :model-value="itemForm.item_category_id"
                    :options="itemCategoryOptions"
                    :placeholder="t('Select category')"
                    :button-label="t('New')"
                    :button-title="t('Add a new category')"
                    :modal-title="t('New category')"
                    :name-placeholder="t('e.g. Beverages')"
                    @update:model-value="(v) => (itemForm.item_category_id = v)"
                />
                <p v-if="itemForm.errors.item_category_id" class="mt-1 text-sm text-danger">{{ itemForm.errors.item_category_id }}</p>
            </div>
            <div>
                <Label class="mb-1">{{ t('Unit') }} <span class="text-danger">*</span></Label>
                <Input v-model="itemForm.unit" type="text" :placeholder="t('e.g. pcs')" required />
                <p v-if="itemForm.errors.unit" class="mt-1 text-sm text-danger">{{ itemForm.errors.unit }}</p>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <Label class="mb-1">{{ t('Sale Rate') }}</Label>
                    <Input v-model="itemForm.sale_rate" type="number" min="0" step="0.0001" :placeholder="t('Optional')" />
                    <p v-if="itemForm.errors.sale_rate" class="mt-1 text-sm text-danger">{{ itemForm.errors.sale_rate }}</p>
                </div>
                <div>
                    <Label class="mb-1">{{ t('Purchase Rate') }}</Label>
                    <Input v-model="itemForm.purchase_rate" type="number" min="0" step="0.0001" :placeholder="t('Optional')" />
                    <p v-if="itemForm.errors.purchase_rate" class="mt-1 text-sm text-danger">{{ itemForm.errors.purchase_rate }}</p>
                </div>
            </div>
            <div>
                <CheckboxField
                    id="sale-item-is-vatable"
                    v-model="itemForm.is_vatable"
                    :label="t('Vatable (taxable)')"
                    :hint="t('VAT applies to this item. Leave unticked for a non-taxable item.')"
                />
                <p v-if="itemForm.errors.is_vatable" class="mt-1 text-sm text-danger">{{ itemForm.errors.is_vatable }}</p>
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" tone="purple" type="button" @click="$emit('close')">{{ t('Cancel') }}</Button>
            <Button variant="primary" tone="purple" type="button" :disabled="itemForm.processing" @click="$emit('submit')">
                {{ t('Create item') }}
            </Button>
        </template>
    </Modal>
</template>
