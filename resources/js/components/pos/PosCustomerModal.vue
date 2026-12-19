<script setup>
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';
import AreaSelect from '@/components/parties/AreaSelect.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
/**
 * Quick "+ New customer" modal. Reuses the existing POST /customers endpoint
 * (same fields, same route) with `quick_add`, so the controller redirects back
 * to /pos and the page stays mounted - carts and payment fields intact - while
 * its props reload with the new customer. On success it emits `created` with
 * the submitted name so the page can select it; errors keep the modal open.
 */
const props = defineProps({
    areas: { type: Array, default: () => [] },
});
const open = defineModel('open', { type: Boolean, default: false });
const emit = defineEmits(['created']);

const customerForm = useForm({ name: '', mobile_no: '', tpin: '', area_id: null });

watch(open, () => {
    customerForm.reset();
    customerForm.clearErrors();
});

function closeModal() {
    open.value = false;
}

function submitCustomer() {
    if (customerForm.processing) {
        return;
    }

    const name = customerForm.name;

    customerForm.transform((data) => ({ ...data, quick_add: true })).post('/customers', {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => emit('created', name),
    });
}
</script>

<template>
    <Modal :open="open" :title="t('New customer')" size="compact" @update:open="(v) => (v ? null : closeModal())">
        <form class="flex flex-col gap-4" @submit.prevent="submitCustomer">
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
                id="pos-customer-area"
                :tr="t"
                v-model="customerForm.area_id"
                :areas="areas"
                :error="customerForm.errors.area_id"
            />
        </form>
        <template #footer>
            <Button variant="secondary" tone="purple" type="button" @click="closeModal">{{ t('Cancel') }}</Button>
            <Button variant="primary" tone="purple" type="button" :disabled="customerForm.processing" @click="submitCustomer">
                {{ t('Create customer') }}
            </Button>
        </template>
    </Modal>
</template>
