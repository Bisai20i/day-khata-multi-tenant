<script setup>
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
defineProps({
    open: { type: Boolean, default: false },
    lineIndex: { type: Number, default: null },
    lines: { type: Array, default: () => [] },
    itemsById: { type: Object, required: true },
});

const quantity = defineModel('quantity', { type: String, default: '' });
const emit = defineEmits(['close', 'confirm']);
</script>

<template>
    <Modal :open="open" :title="t('Split into a new cart')" size="compact" @update:open="(v) => (v ? null : emit('close'))">
        <div v-if="lineIndex !== null" class="flex flex-col gap-3 text-sm">
            <p class="text-text-muted">
                {{ itemsById[lines[lineIndex]?.item_id]?.name ?? t('Item') }} - {{ t('current quantity') }}
                {{ lines[lineIndex]?.quantity }}
            </p>
            <div>
                <Label class="mb-1">{{ t('Quantity to move to a new cart') }}</Label>
                <Input v-model="quantity" type="number" min="0" step="0.0001" :placeholder="t('e.g. 1')" />
            </div>
        </div>
        <template #footer>
            <Button variant="secondary" tone="purple" type="button" @click="emit('close')">{{ t('Cancel') }}</Button>
            <Button variant="primary" tone="purple" type="button" @click="emit('confirm')">{{ t('Split') }}</Button>
        </template>
    </Modal>
</template>
