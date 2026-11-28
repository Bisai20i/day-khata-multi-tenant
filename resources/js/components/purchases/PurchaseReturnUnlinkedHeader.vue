<script setup>
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchSelect from '@/components/branch/BranchSelect.vue';
import PurchaseSideProjectField from '@/components/purchases/PurchaseSideProjectField.vue';

// Header card of the unlinked purchase return (PurchaseReturnUnlinkedForm.vue):
// branch, date, supplier, reason, store, VAT rate and project. `form` is the
// parent's own Inertia form, edited in place (same as PurchaseReturnLinesTable).
defineProps({
    form: { type: Object, required: true },
    supplierOptions: { type: Array, default: () => [] },
    storeOptions: { type: Array, default: () => [] },
    projects: { type: Array, default: () => [] },
    // Branch picker (useBranchField): rendered only for a multi-branch company.
    showPicker: { type: Boolean, default: false },
    branchOptions: { type: Array, default: () => [] },
});

const branchId = defineModel('branchId', { type: [Number, null], default: null });
</script>

<template>
    <Card variant="panel" class="!p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <!-- A multi-branch company picks the branch the return is filed in
                 (BranchSelect renders nothing otherwise, and shows branch_id's error). -->
            <div v-if="showPicker">
                <BranchSelect v-model="branchId" :options="branchOptions" :error="form.errors.branch_id" />
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="unlinked-return-date">Return date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Bikram Sambat date the goods went back to the supplier." />
                </div>
                <NepaliDateInput
                    id="unlinked-return-date"
                    v-model="form.date"
                    required
                    :aria-describedby="form.errors.date ? 'unlinked-return-date-error' : undefined"
                />
                <p v-if="form.errors.date" id="unlinked-return-date-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.date }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="unlinked-return-supplier">Supplier</Label>
                    <InfoTip text="Optional. Needed only to credit the refund to a supplier's account." />
                </div>
                <Combobox
                    id="unlinked-return-supplier"
                    :model-value="form.supplier_id"
                    :options="supplierOptions"
                    placeholder="Optional"
                    :aria-describedby="form.errors.supplier_id ? 'unlinked-return-supplier-error' : undefined"
                    @update:model-value="(v) => (form.supplier_id = v)"
                />
                <p v-if="form.errors.supplier_id" id="unlinked-return-supplier-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.supplier_id }}</p>
            </div>
            <div>
                <Label for="unlinked-return-reason" class="mb-1">Reason for return <span class="text-danger" aria-hidden="true">*</span></Label>
                <Input
                    id="unlinked-return-reason"
                    v-model="form.reason"
                    type="text"
                    maxlength="255"
                    placeholder="e.g. Damaged goods"
                    required
                    :aria-describedby="form.errors.reason ? 'unlinked-return-reason-error' : undefined"
                />
                <p v-if="form.errors.reason" id="unlinked-return-reason-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.reason }}</p>
            </div>
            <div>
                <Label for="unlinked-return-store" class="mb-1">Store</Label>
                <Combobox
                    id="unlinked-return-store"
                    :model-value="form.store_id"
                    :options="storeOptions"
                    placeholder="Default store"
                    :aria-describedby="form.errors.store_id ? 'unlinked-return-store-error' : undefined"
                    @update:model-value="(v) => (form.store_id = v)"
                />
                <p v-if="form.errors.store_id" id="unlinked-return-store-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.store_id }}</p>
            </div>
            <div>
                <Label for="unlinked-return-vat-rate" class="mb-1">VAT rate (%)</Label>
                <Input
                    id="unlinked-return-vat-rate"
                    v-model="form.vat_rate"
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    :aria-describedby="form.errors.vat_rate ? 'unlinked-return-vat-rate-error' : undefined"
                />
                <p v-if="form.errors.vat_rate" id="unlinked-return-vat-rate-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.vat_rate }}</p>
            </div>
            <PurchaseSideProjectField
                v-if="projects.length > 0"
                id="unlinked-purchase-return-project"
                v-model="form.project_id"
                :projects="projects"
                :error="form.errors.project_id"
            />
        </div>
    </Card>
</template>
