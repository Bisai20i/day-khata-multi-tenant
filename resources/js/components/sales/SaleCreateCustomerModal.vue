<script setup>
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';
import AreaSelect from '@/components/parties/AreaSelect.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
defineProps({
    open: { type: Boolean, default: false },
    customerForm: { type: Object, required: true },
    areas: { type: Array, default: () => [] },
});

defineEmits(['close', 'submit']);
</script>

<template>
    <!-- Quick "+ New customer" -->
    <Modal :open="open" :title="t('New customer')" size="compact" @update:open="(v) => (v ? null : $emit('close'))">
        <form class="flex flex-col gap-4" @submit.prevent="$emit('submit')">
            <div>
                <Label class="mb-1">{{ t('Name') }}</Label>
                <Input v-model="customerForm.name" type="text" :placeholder="t('e.g. Ram Sharma')" required />
                <p v-if="customerForm.errors.name" class="mt-1 text-sm text-danger">{{ customerForm.errors.name }}</p>
            </div>
            <div>
                <Label class="mb-1">{{ t('Mobile No') }}</Label>
                <Input v-model="customerForm.mobile_no" type="text" placeholder="98XXXXXXXX" />
                <p v-if="customerForm.errors.mobile_no" class="mt-1 text-sm text-danger">{{ customerForm.errors.mobile_no }}</p>
            </div>
            <div>
                <Label class="mb-1">{{ t('TPIN (PAN/VAT No)') }}</Label>
                <Input v-model="customerForm.tpin" type="text" maxlength="50" :placeholder="t('Optional')" />
                <p v-if="customerForm.errors.tpin" class="mt-1 text-sm text-danger">{{ customerForm.errors.tpin }}</p>
            </div>
            <AreaSelect
                id="quick-customer-area"
                :tr="t"
                v-model="customerForm.area_id"
                :areas="areas"
                :error="customerForm.errors.area_id"
            />
        </form>
        <template #footer>
            <Button variant="secondary" tone="purple" type="button" @click="$emit('close')">{{ t('Cancel') }}</Button>
            <Button variant="primary" tone="purple" type="button" :disabled="customerForm.processing" @click="$emit('submit')">
                {{ t('Create customer') }}
            </Button>
        </template>
    </Modal>
</template>
