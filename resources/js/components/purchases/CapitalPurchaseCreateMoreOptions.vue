<script setup>
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';

// The rare fields of a capital / service bill (store, supplier PAN, bill
// discount, VAT rate), shown from the totals bar's "More options" toggle.
// `form` is the parent's own useForm, edited in place; the % / Rs switch of the
// bill discount is the parent's (it needs the computed totals).
defineProps({
    form: { type: Object, required: true },
    storeOptions: { type: Array, default: () => [] },
    vatRateOptions: { type: Array, default: () => [] },
});

defineEmits(['toggle-discount-type']);
</script>

<template>
    <div class="flex flex-col gap-4 border-[1.5px] border-border bg-bg-subtle p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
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
                    <Label for="cp-discount">Discount on whole bill</Label>
                    <InfoTip text="Taken off the lines' subtotal before VAT. Use % or Rs with the button." />
                </div>
                <Input
                    id="cp-discount"
                    v-model="form.discount"
                    type="number"
                    min="0"
                    step="0.01"
                    inputmode="decimal"
                    :max="form.discount_type === 'percentage' ? 100 : undefined"
                    :placeholder="form.discount_type === 'percentage' ? '%' : '0.00'"
                    :aria-describedby="form.errors.discount || form.errors.discount_type ? 'cp-discount-error' : undefined"
                >
                    <template #addon>
                        <button
                            type="button"
                            class="flex h-9 w-9 shrink-0 items-center justify-center text-[10px] font-bold text-text-muted hover:text-primary"
                            title="Click to switch between % and Rs discount"
                            aria-label="Bill discount type: switch between percent and rupees"
                            @click="$emit('toggle-discount-type')"
                        >
                            {{ form.discount_type === 'percentage' ? '%' : 'Rs' }}
                        </button>
                    </template>
                </Input>
                <p v-if="form.errors.discount || form.errors.discount_type" id="cp-discount-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.discount || form.errors.discount_type }}</p>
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
