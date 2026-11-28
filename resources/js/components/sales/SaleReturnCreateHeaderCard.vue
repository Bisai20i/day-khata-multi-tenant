<script setup>
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Combobox from '@/components/ui/Combobox.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';
import BranchSelect from '@/components/branch/BranchSelect.vue';
import { formatMoney } from '@/lib/money';

// Date / store / reason (and customer for a return without a bill) of a sales
// return: the same card as SaleCreateCustomerCard. A linked return also shows
// the invoice it is against; an unlinked one explains what it is for and holds
// the branch picker and the PAN switch.
defineProps({
    form: { type: Object, required: true },
    isUnlinked: { type: Boolean, default: false },
    selectedSale: { type: Object, default: null },
    invoiceSettings: { type: Object, default: () => ({ default_vat_rate: '13.00' }) },
    customerOptions: { type: Array, default: () => [] },
    storeOptions: { type: Array, default: () => [] },
    projectOptions: { type: Array, default: () => [] },
    showProject: { type: Boolean, default: false },
    branchOptions: { type: Array, default: () => [] },
    showBranchPicker: { type: Boolean, default: false },
});

defineEmits(['change-sale']);

const branchId = defineModel('branchId', { type: [Number, null], default: null });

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
    <Card variant="panel" class="flex flex-col gap-4 !p-4">
        <p v-if="isUnlinked" class="text-sm text-text-muted">
            Use this for goods returned against a bill this system never issued: a pre-cutover sale, a walk-in
            who lost their receipt, or a paper invoice from before you went live. It posts a credit note
            straight away at the company VAT rate of {{ invoiceSettings.default_vat_rate }}%.
        </p>

        <div v-else-if="selectedSale" class="flex items-center justify-between gap-2">
            <div class="text-sm">
                <span class="font-bold text-text-strong">{{ selectedSale.invoice_number ?? `#${selectedSale.id}` }}</span>
                <span class="text-text-muted"> - {{ selectedSale.customer ?? '-' }} - {{ selectedSale.date }} - {{ formatMoney(selectedSale.total) }}</span>
                <BranchBadge :branch-id="selectedSale.branch_id ?? null" class="ml-2" />
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="$emit('change-sale')">Change invoice</Button>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div v-if="isUnlinked">
                <div class="mb-1 flex items-center gap-1">
                    <Label for="sales-return-customer">Customer <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Who is being credited. Walk-in customer is the usual choice for a return with no bill." />
                </div>
                <div @keydown.enter="blockEnterSubmit">
                    <Combobox
                        id="sales-return-customer"
                        :model-value="form.customer_id"
                        :options="customerOptions"
                        placeholder="Who is being credited"
                        :aria-describedby="form.errors.customer_id ? 'sales-return-customer-error' : undefined"
                        @update:model-value="(value) => (form.customer_id = value)"
                    />
                </div>
                <p v-if="form.errors.customer_id" id="sales-return-customer-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.customer_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="sales-return-date">Return date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip :text="isUnlinked ? 'Bikram Sambat (Nepali) date of the return.' : `Bikram Sambat (Nepali) date of the return, on or after the invoice date ${selectedSale?.date}.`" />
                </div>
                <NepaliDateInput id="sales-return-date" v-model="form.date" required :aria-describedby="form.errors.date ? 'sales-return-date-error' : undefined" />
                <p v-if="form.errors.date" id="sales-return-date-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.date }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="sales-return-store">Store</Label>
                    <InfoTip :text="isUnlinked ? 'The store the returned goods are added back to. Leave empty for the default store.' : 'The store the invoice went out of; the returned goods are added back here.'" />
                </div>
                <div @keydown.enter="blockEnterSubmit">
                    <Combobox
                        id="sales-return-store"
                        :model-value="form.store_id"
                        :options="storeOptions"
                        :placeholder="isUnlinked ? 'Default store' : 'Store the invoice went out of'"
                        :aria-describedby="form.errors.store_id ? 'sales-return-store-error' : undefined"
                        @update:model-value="(value) => (form.store_id = value)"
                    />
                </div>
                <p v-if="form.errors.store_id" id="sales-return-store-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.store_id }}</p>
            </div>
            <div v-if="showBranchPicker">
                <BranchSelect v-model="branchId" :options="branchOptions" :error="form.errors.branch_id" />
            </div>
            <div v-if="showProject">
                <div class="mb-1 flex items-center gap-1">
                    <Label for="sales-return-project">Project</Label>
                    <InfoTip text="The cost centre this return is booked against. A return against an invoice starts on that invoice's project." />
                </div>
                <div @keydown.enter="blockEnterSubmit">
                    <Combobox
                        id="sales-return-project"
                        :model-value="form.project_id"
                        :options="projectOptions"
                        placeholder="No project"
                        :aria-describedby="form.errors.project_id ? 'sales-return-project-error' : undefined"
                        @update:model-value="(value) => (form.project_id = value)"
                    />
                </div>
                <p v-if="form.errors.project_id" id="sales-return-project-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.project_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="sales-return-reason">Reason</Label>
                    <InfoTip text="Why the goods came back, for your own records." />
                </div>
                <Input id="sales-return-reason" v-model="form.reason" type="text" placeholder="Optional" :aria-describedby="form.errors.reason ? 'sales-return-reason-error' : undefined" />
                <p v-if="form.errors.reason" id="sales-return-reason-error" class="mt-1 text-sm text-danger" role="alert" data-server-error>{{ form.errors.reason }}</p>
            </div>
        </div>

        <div v-if="isUnlinked">
            <label class="flex cursor-pointer items-center gap-2 text-xs text-text-muted">
                <input v-model="form.non_taxable" type="checkbox" class="size-4 border-[1.5px] border-border" />
                <span class="font-semibold text-text-base">Non-taxable (PAN) return</span>
            </label>
            <p v-if="form.non_taxable" class="mt-1 text-xs text-text-muted">No VAT is applied to this return.</p>
        </div>
    </Card>
</template>
