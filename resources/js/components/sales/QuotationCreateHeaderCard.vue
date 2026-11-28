<script setup>
import { computed } from 'vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Combobox from '@/components/ui/Combobox.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchSelect from '@/components/branch/BranchSelect.vue';

// Customer / date / reference of a quotation - the same card as
// SaleCreateCustomerCard, minus the chalani field and the quick-add "+".
// The branch picker (a new quotation of a multi-branch company only) sits
// here rather than behind More options: it decides where the sale is billed.
const props = defineProps({
    form: { type: Object, required: true },
    customers: { type: Array, default: () => [] },
    branchOptions: { type: Array, default: () => [] },
    showBranchPicker: { type: Boolean, default: false },
});

const branchId = defineModel('branchId', { type: [Number, null], default: null });

// is_combined marks a customer that is also a supplier (shared account).
const customerOptions = computed(() =>
    props.customers.map((c) => ({
        value: c.id,
        label: c.name,
        meta: c.is_combined ? 'Both' : undefined,
        metaClass: 'text-primary',
    })),
);

// aria-describedby names the error message only while that message exists.
function describedBy(helpId, errorId, hasError) {
    return [helpId, hasError ? errorId : null].filter(Boolean).join(' ') || undefined;
}
</script>

<template>
    <Card variant="panel" class="!p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="quotation-customer">Customer <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="The customer this price offer is for." />
                </div>
                <!-- Enter with nothing highlighted must not submit the quotation;
                     with an option highlighted reka selects it and stops the key
                     itself, so it never reaches this wrapper. -->
                <div @keydown.enter.prevent>
                    <Combobox
                        id="quotation-customer"
                        :model-value="form.customer_id"
                        :options="customerOptions"
                        placeholder="Select customer"
                        :aria-describedby="describedBy('quotation-customer-help', 'quotation-customer-error', !!form.errors.customer_id)"
                        @update:model-value="(v) => (form.customer_id = v)"
                    />
                </div>
                <p id="quotation-customer-help" class="sr-only">The customer this price offer is for.</p>
                <p v-if="form.errors.customer_id" id="quotation-customer-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.customer_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="quotation-date">Quotation date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Bikram Sambat (Nepali) date of the quotation." />
                </div>
                <NepaliDateInput id="quotation-date" v-model="form.date" required :aria-describedby="describedBy('quotation-date-help', 'quotation-date-error', !!form.errors.date)" />
                <p id="quotation-date-help" class="sr-only">Bikram Sambat (Nepali) date of the quotation.</p>
                <p v-if="form.errors.date" id="quotation-date-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.date }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="quotation-reference">Reference number</Label>
                    <InfoTip text="Your own quotation number. Left blank, the system numbers it QUO-<id> on the printout." />
                </div>
                <Input id="quotation-reference" v-model="form.reference_number" type="text" placeholder="Optional" :aria-describedby="describedBy(null, 'quotation-reference-error', !!form.errors.reference_number)" />
                <p v-if="form.errors.reference_number" id="quotation-reference-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.reference_number }}</p>
            </div>
            <div v-if="showBranchPicker">
                <BranchSelect v-model="branchId" :options="branchOptions" :error="form.errors.branch_id" />
            </div>
        </div>
    </Card>
</template>
