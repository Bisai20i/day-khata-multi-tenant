<script setup>
import { nextTick } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Modal from '@/components/ui/Modal.vue';
import Label from '@/components/ui/Label.vue';
import AreaSelect from '@/components/parties/AreaSelect.vue';
import { findCreatedByName } from '@/lib/formModal';

/**
 * Self-contained "+ New supplier" quick-add for pages that embed a supplier
 * picker (the Capital & Service bill form). Same shape as the supplier modal
 * of Purchases/Create.vue (usePurchaseCreateQuickAdd + PurchaseCreateModals),
 * but it owns its form so a page needs only `v-model:open`, the reloaded
 * `suppliers` prop and a `created` handler.
 *
 * The post carries `quick_add`, so SupplierController::store() redirects back
 * to the page the user is on instead of the Suppliers index. With
 * preserveState the open, unsaved bill stays mounted while the page's props
 * reload with the new row, which is picked out by name once they have flowed
 * down (next tick) and handed to the parent as `created(supplierId)`.
 * Validation errors stay on this form; it closes only on success.
 */
const props = defineProps({
    // The page's reloaded `suppliers` prop - searched for the new row.
    suppliers: { type: Array, default: () => [] },
    // Optional Area picker; hidden while the page supplies no areas.
    areas: { type: Array, default: () => [] },
});

const emit = defineEmits(['created']);

const open = defineModel('open', { type: Boolean, default: false });

const supplierForm = useForm({ name: '', mobile_no: '', tpin: '', area_id: null });

function reset() {
    supplierForm.reset();
    supplierForm.clearErrors();
}

function close() {
    open.value = false;
    reset();
}

function onOpenChange(value) {
    if (value) {
        // Always start from a blank form, like the Purchases quick-add.
        reset();
        open.value = true;

        return;
    }

    close();
}

function submit() {
    if (supplierForm.processing) {
        return;
    }

    // The server collapses runs of whitespace in the name; match on that form.
    const name = String(supplierForm.name ?? '').replace(/\s+/g, ' ');

    supplierForm.transform((data) => ({ ...data, quick_add: true })).post('/suppliers', {
        preserveState: true,
        preserveScroll: true,
        onSuccess: async () => {
            close();
            await nextTick();
            const match = findCreatedByName(props.suppliers, name);
            if (match) {
                emit('created', match.id);
            }
        },
    });
}
</script>

<template>
    <Modal :open="open" title="New supplier" size="compact" @update:open="onOpenChange">
        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <div>
                <Label class="mb-1" for="quick-supplier-name">Name</Label>
                <Input id="quick-supplier-name" v-model="supplierForm.name" type="text" placeholder="e.g. ABC Traders" required />
                <p v-if="supplierForm.errors.name" class="mt-1 text-sm text-danger">{{ supplierForm.errors.name }}</p>
            </div>
            <div>
                <Label class="mb-1" for="quick-supplier-mobile">Mobile No</Label>
                <Input id="quick-supplier-mobile" v-model="supplierForm.mobile_no" type="text" placeholder="98XXXXXXXX" />
                <p v-if="supplierForm.errors.mobile_no" class="mt-1 text-sm text-danger">{{ supplierForm.errors.mobile_no }}</p>
            </div>
            <div>
                <Label class="mb-1" for="quick-supplier-tpin">TPIN</Label>
                <Input id="quick-supplier-tpin" v-model="supplierForm.tpin" type="text" maxlength="50" placeholder="Optional" />
                <p v-if="supplierForm.errors.tpin" class="mt-1 text-sm text-danger">{{ supplierForm.errors.tpin }}</p>
            </div>
            <AreaSelect
                v-if="areas.length > 0"
                id="quick-supplier-area"
                v-model="supplierForm.area_id"
                :areas="areas"
                :error="supplierForm.errors.area_id"
            />
        </form>
        <template #footer>
            <Button variant="secondary" tone="purple" type="button" @click="close">Cancel</Button>
            <Button variant="primary" tone="purple" type="button" :disabled="supplierForm.processing" @click="submit">
                Create supplier
            </Button>
        </template>
    </Modal>
</template>
