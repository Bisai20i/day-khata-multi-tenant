<script setup>
import Combobox from '@/components/ui/Combobox.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney } from '@/lib/money';

// The refund, shared by both shapes: either a single account pays the whole
// credit back (leave both amounts blank), or the cash and bank legs are
// entered and must add up to the refund due exactly (CONTRACTS C3,
// assertExactSplit). Toggled from the sticky bar like the sale's More options.
defineProps({
    form: { type: Object, required: true },
    refundAccountOptions: { type: Array, default: () => [] },
    refundDue: { type: String, required: true },
    refundSplitError: { type: String, default: null },
});

/**
 * Enter inside a combobox text box with no highlighted option must not
 * submit the whole return. Reka stops the event itself when it picks a
 * highlighted option, so only the leftover Enter reaches this handler.
 */
function blockEnterSubmit(event) {
    if (event.target?.tagName === 'INPUT') {
        event.preventDefault();
    }
}
</script>

<template>
    <div class="grid grid-cols-1 gap-4 border-[1.5px] border-border bg-bg-subtle p-4 sm:grid-cols-3">
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="sales-return-refund-account">Refund via (optional)</Label>
                <InfoTip text="Cash and bank accounts only. Leave empty to only reduce what the customer owes." />
            </div>
            <div @keydown.enter="blockEnterSubmit">
                <Combobox
                    id="sales-return-refund-account"
                    :model-value="form.refund_account_id"
                    :options="refundAccountOptions"
                    placeholder="No refund - credit note only"
                    :aria-describedby="form.errors.refund_account_id ? 'sales-return-refund-account-error' : undefined"
                    @update:model-value="(value) => (form.refund_account_id = value)"
                />
            </div>
            <p v-if="form.errors.refund_account_id" id="sales-return-refund-account-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.refund_account_id }}</p>
        </div>
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="sales-return-refund-cash">Refund in cash</Label>
                <InfoTip text="Only to split the refund between cash and bank. Cash and bank must add up to the refund due." />
            </div>
            <Input id="sales-return-refund-cash" v-model="form.refund_cash_amount" type="text" inputmode="decimal" placeholder="Leave blank for no split" :aria-describedby="form.errors.refund_cash_amount ? 'sales-return-refund-cash-error' : undefined" @keydown.enter.prevent />
            <p v-if="form.errors.refund_cash_amount" id="sales-return-refund-cash-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.refund_cash_amount }}</p>
        </div>
        <div>
            <div class="mb-1 flex items-center gap-1">
                <Label for="sales-return-refund-bank">Refund from bank</Label>
                <InfoTip text="The bank part of a split refund, paid out of the account chosen under Refund via." />
            </div>
            <Input id="sales-return-refund-bank" v-model="form.refund_bank_amount" type="text" inputmode="decimal" placeholder="Leave blank for no split" :aria-describedby="form.errors.refund_bank_amount ? 'sales-return-refund-due sales-return-refund-bank-error' : 'sales-return-refund-due'" @keydown.enter.prevent />
            <p id="sales-return-refund-due" class="mt-1 text-xs text-text-muted">Refund due: {{ formatMoney(refundDue) }}</p>
            <p v-if="form.errors.refund_bank_amount" id="sales-return-refund-bank-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.refund_bank_amount }}</p>
        </div>
        <p v-if="refundSplitError" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger sm:col-span-3" role="alert">
            {{ refundSplitError }}
        </p>
    </div>
</template>
