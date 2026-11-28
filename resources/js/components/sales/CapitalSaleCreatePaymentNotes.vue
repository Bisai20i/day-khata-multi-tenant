<script setup>
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';

// Payment and Notes side by side, the same arrangement as SaleCreatePaymentNotes.
// Whether the cash + bank split adds up is reported by the sticky totals bar,
// like on a sale.
defineProps({
    form: { type: Object, required: true },
    // Bank account choices ({ value, label }).
    accountOptions: { type: Array, default: () => [] },
    showBankAccount: { type: Boolean, default: false },
    showPartialSplit: { type: Boolean, default: false },
});

const paymentModeOptions = [
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
    { value: 'partial', label: 'Partial (Cash + Bank)' },
    { value: 'credit', label: 'Credit' },
];
</script>

<template>
    <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
        <Card variant="panel" class="!p-4">
            <template #title>
                <div class="flex items-center gap-1">
                    <span>Payment</span>
                    <InfoTip text="Credit = customer pays later and the amount goes on their account." />
                    <span id="capital-sale-payment-help" class="sr-only">Credit = customer pays later and the amount goes on their account.</span>
                </div>
            </template>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <Label for="capital-sale-payment-mode" class="mb-1">Payment type <span class="text-danger" aria-hidden="true">*</span></Label>
                    <Select
                        id="capital-sale-payment-mode"
                        :model-value="form.payment_mode"
                        :options="paymentModeOptions"
                        :aria-describedby="form.errors.payment_mode ? 'capital-sale-payment-help capital-sale-payment-mode-error' : 'capital-sale-payment-help'"
                        @update:model-value="(v) => (form.payment_mode = v)"
                    />
                    <p v-if="form.errors.payment_mode" id="capital-sale-payment-mode-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.payment_mode }}</p>
                </div>
                <div v-if="showBankAccount">
                    <Label for="capital-sale-bank-account" class="mb-1">Bank account <span class="text-danger" aria-hidden="true">*</span></Label>
                    <Combobox
                        id="capital-sale-bank-account"
                        :model-value="form.bank_account_id"
                        :options="accountOptions"
                        placeholder="Select bank account"
                        :aria-describedby="form.errors.bank_account_id ? 'capital-sale-bank-account-error' : undefined"
                        @update:model-value="(v) => (form.bank_account_id = v)"
                    />
                    <p v-if="form.errors.bank_account_id" id="capital-sale-bank-account-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_account_id }}</p>
                </div>
            </div>

            <div v-if="showPartialSplit" class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <Label for="capital-sale-cash-amount" class="mb-1">Cash received (Rs)</Label>
                    <Input id="capital-sale-cash-amount" v-model="form.cash_amount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" :aria-describedby="form.errors.cash_amount ? 'capital-sale-cash-error' : undefined" />
                    <p v-if="form.errors.cash_amount" id="capital-sale-cash-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.cash_amount }}</p>
                </div>
                <div>
                    <Label for="capital-sale-bank-amount" class="mb-1">Bank received (Rs)</Label>
                    <Input id="capital-sale-bank-amount" v-model="form.bank_amount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" :aria-describedby="form.errors.bank_amount ? 'capital-sale-bank-error' : undefined" />
                    <p v-if="form.errors.bank_amount" id="capital-sale-bank-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_amount }}</p>
                </div>
            </div>
        </Card>

        <Card variant="panel" title="Notes" class="!p-4">
            <Label for="capital-sale-narration" class="mb-1">Narration</Label>
            <Input id="capital-sale-narration" v-model="form.narration" type="text" placeholder="Optional" :aria-describedby="form.errors.narration ? 'capital-sale-narration-error' : undefined" />
            <p v-if="form.errors.narration" id="capital-sale-narration-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.narration }}</p>
        </Card>
    </div>
</template>
