<script setup>
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Select from '@/components/ui/Select.vue';
import Label from '@/components/ui/Label.vue';

// Refund card of the unlinked purchase return (PurchaseReturnUnlinkedForm.vue):
// how the refund arrives, the bank account and the cash + bank split. `form` is
// the parent's own Inertia form, edited in place.
defineProps({
    form: { type: Object, required: true },
    refundModeOptions: { type: Array, default: () => [] },
    bankAccountOptions: { type: Array, default: () => [] },
    needsBank: { type: Boolean, default: false },
});
</script>

<template>
    <Card variant="panel" title="Refund" class="!p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="unlinked-return-refund-mode">Refund received as <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip v-if="form.payment_mode === 'credit'" text="Reduces what you owe this supplier. No money changes hands now." />
                </div>
                <Select
                    id="unlinked-return-refund-mode"
                    :model-value="form.payment_mode"
                    :options="refundModeOptions"
                    :aria-describedby="form.errors.payment_mode ? 'unlinked-return-refund-mode-error' : undefined"
                    @update:model-value="(v) => (form.payment_mode = v)"
                />
                <p v-if="form.errors.payment_mode" id="unlinked-return-refund-mode-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.payment_mode }}</p>
            </div>
            <div v-if="needsBank">
                <Label for="unlinked-return-bank-account" class="mb-1">Bank account <span class="text-danger" aria-hidden="true">*</span></Label>
                <Combobox
                    id="unlinked-return-bank-account"
                    :model-value="form.bank_account_id"
                    :options="bankAccountOptions"
                    placeholder="Select the bank account"
                    :aria-describedby="form.errors.bank_account_id ? 'unlinked-return-bank-account-error' : undefined"
                    @update:model-value="(v) => (form.bank_account_id = v)"
                />
                <p v-if="form.errors.bank_account_id" id="unlinked-return-bank-account-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_account_id }}</p>
            </div>
            <template v-if="form.payment_mode === 'partial'">
                <div>
                    <Label for="unlinked-return-cash-amount" class="mb-1">Refunded in cash (Rs.)</Label>
                    <Input
                        id="unlinked-return-cash-amount"
                        v-model="form.cash_amount"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="0.00"
                        :aria-describedby="form.errors.cash_amount ? 'unlinked-return-cash-amount-error' : undefined"
                    />
                    <p v-if="form.errors.cash_amount" id="unlinked-return-cash-amount-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.cash_amount }}</p>
                </div>
                <div>
                    <Label for="unlinked-return-bank-amount" class="mb-1">Refunded to bank (Rs.)</Label>
                    <Input
                        id="unlinked-return-bank-amount"
                        v-model="form.bank_amount"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="0.00"
                        :aria-describedby="form.errors.bank_amount ? 'unlinked-return-bank-amount-error' : undefined"
                    />
                    <p v-if="form.errors.bank_amount" id="unlinked-return-bank-amount-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bank_amount }}</p>
                </div>
            </template>
        </div>
    </Card>
</template>
