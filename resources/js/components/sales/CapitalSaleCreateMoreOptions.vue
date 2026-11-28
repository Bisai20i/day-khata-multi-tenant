<script setup>
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';

// Rare field of a capital sale behind progressive disclosure; toggled from the
// sticky bar in SaleCreateTotalsBar.
defineProps({
    form: { type: Object, required: true },
});
</script>

<template>
    <div class="grid grid-cols-1 gap-4 border-[1.5px] border-border bg-bg-subtle p-4 sm:grid-cols-3">
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="capital-sale-vat-rate">VAT rate (%) <span class="text-danger" aria-hidden="true">*</span></Label>
                <InfoTip text="Applied to lines marked Taxable." />
            </div>
            <Input
                id="capital-sale-vat-rate"
                v-model="form.vat_rate"
                type="number"
                min="0"
                max="100"
                step="0.01"
                inputmode="decimal"
                required
                :aria-describedby="form.errors.vat_rate ? 'capital-sale-vat-rate-error' : undefined"
            />
            <p v-if="form.errors.vat_rate" id="capital-sale-vat-rate-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.vat_rate }}</p>
        </div>
    </div>
</template>
