<script setup>
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';

// Rare fields of a quotation behind progressive disclosure; toggled from the
// sticky bar in SaleCreateTotalsBar. A quotation stores a flat rupee header
// discount. Its VAT rate is the company's rate and is shown, not edited: a
// sale is always billed at that rate, so a quote at any other could not convert.
defineProps({
    form: { type: Object, required: true },
});
</script>

<template>
    <div class="grid grid-cols-1 gap-4 border-[1.5px] border-border bg-bg-subtle p-4 sm:grid-cols-2">
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="quotation-discount">Discount on whole quotation (Rs)</Label>
                <InfoTip text="A flat rupee amount taken off the subtotal." />
            </div>
            <Input id="quotation-discount" v-model="form.discount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" />
            <p v-if="form.errors.discount" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.discount }}</p>
        </div>
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="quotation-vat-rate">VAT rate (%)</Label>
                <InfoTip text="Charged on vatable items only. It is the company's VAT rate, the same rate the sale is billed at; change it in company settings." />
            </div>
            <Input id="quotation-vat-rate" :model-value="form.vat_rate" type="text" readonly aria-readonly="true" class="bg-bg-subtle" />
            <p v-if="form.errors.vat_rate" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.vat_rate }}</p>
        </div>
    </div>
</template>
