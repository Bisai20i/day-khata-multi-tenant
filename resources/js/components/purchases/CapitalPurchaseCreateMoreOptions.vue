<script setup>
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';

// The rare fields of a capital / service bill (store, supplier PAN, VAT rate),
// shown from the totals bar's "More options" toggle. `form` is the parent's
// own useForm, edited in place.
defineProps({
    form: { type: Object, required: true },
    storeOptions: { type: Array, default: () => [] },
    vatRateOptions: { type: Array, default: () => [] },
});
</script>

<template>
    <div class="flex flex-col gap-4 border-[1.5px] border-border bg-bg-subtle p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <Label for="cp-store" class="mb-1">Store</Label>
                <Combobox
                    id="cp-store"
                    :model-value="form.store_id"
                    :options="storeOptions"
                    placeholder="Default store"
                    :aria-describedby="form.errors.store_id ? 'cp-store-error' : undefined"
                    @update:model-value="(v) => (form.store_id = v)"
                />
                <p v-if="form.errors.store_id" id="cp-store-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.store_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-supplier-pan">Supplier PAN number</Label>
                    <InfoTip text="Filled from the supplier record; change it if the bill carries a different one." />
                </div>
                <Input
                    id="cp-supplier-pan"
                    v-model="form.supplier_pan"
                    type="text"
                    placeholder="From the supplier record"
                    :aria-describedby="form.errors.supplier_pan ? 'cp-supplier-pan-error' : undefined"
                />
                <p v-if="form.errors.supplier_pan" id="cp-supplier-pan-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.supplier_pan }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-vat-rate">VAT rate (%) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Charged only on lines ticked Taxable." />
                </div>
                <Select
                    id="cp-vat-rate"
                    :model-value="form.vat_rate"
                    :options="vatRateOptions"
                    :aria-describedby="form.errors.vat_rate ? 'cp-vat-rate-error' : undefined"
                    @update:model-value="(v) => (form.vat_rate = v)"
                />
                <p v-if="form.errors.vat_rate" id="cp-vat-rate-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.vat_rate }}</p>
            </div>
        </div>
    </div>
</template>
