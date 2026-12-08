<script setup>
import { Plus } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchSelect from '@/components/branch/BranchSelect.vue';

// Supplier / date / bill number / type / project / branch of a capital or
// service bill. The branch picker (multi-branch company and a user with more
// than one branch only) sits here rather than behind More options: it decides
// where the bill is posted. `form` is the parent's own useForm, edited in place.
defineProps({
    form: { type: Object, required: true },
    supplierOptions: { type: Array, default: () => [] },
    supplierRequired: { type: Boolean, default: false },
    typeOptions: { type: Array, default: () => [] },
    projectOptions: { type: Array, default: () => [] },
    hasProjects: { type: Boolean, default: false },
    noProjectValue: { type: String, default: 'none' },
    branchOptions: { type: Array, default: () => [] },
    showBranchPicker: { type: Boolean, default: false },
    // POST /suppliers is gated suppliers.create, so the "+" quick-add button
    // is hidden without it (same as PurchaseCreateSupplierCard).
    canAddSupplier: { type: Boolean, default: false },
});

defineEmits(['add-supplier']);

const branchId = defineModel('branchId', { type: [Number, null], default: null });
</script>

<template>
    <Card variant="panel" class="!p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-supplier">
                        Supplier <span v-if="supplierRequired" class="text-danger" aria-hidden="true">*</span>
                    </Label>
                    <InfoTip text="Required when you pay on credit or part-pay." />
                </div>
                <Combobox
                    id="cp-supplier"
                    :model-value="form.supplier_id"
                    :options="supplierOptions"
                    placeholder="Optional unless credit/partial"
                    :aria-describedby="form.errors.supplier_id ? 'cp-supplier-error' : undefined"
                    @update:model-value="(v) => (form.supplier_id = v)"
                >
                    <template v-if="canAddSupplier" #addon>
                        <button
                            type="button"
                            class="flex items-center justify-center text-text-muted hover:text-primary"
                            aria-label="Add new supplier"
                            title="Add new supplier"
                            @click="$emit('add-supplier')"
                        >
                            <Plus class="h-3.5 w-3.5" />
                        </button>
                    </template>
                </Combobox>
                <p v-if="form.errors.supplier_id" id="cp-supplier-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.supplier_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-date">Purchase date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Bikram Sambat date on the supplier's bill." />
                </div>
                <NepaliDateInput id="cp-date" v-model="form.date" required :aria-describedby="form.errors.date ? 'cp-date-error' : undefined" />
                <p v-if="form.errors.date" id="cp-date-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.date }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-bill-number">Supplier bill number</Label>
                    <InfoTip text="Optional. Helps you match this entry to the paper bill." />
                </div>
                <Input
                    id="cp-bill-number"
                    v-model="form.bill_number"
                    type="text"
                    placeholder="Number printed on the bill"
                    :aria-describedby="form.errors.bill_number ? 'cp-bill-number-error' : undefined"
                />
                <p v-if="form.errors.bill_number" id="cp-bill-number-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.bill_number }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-type">Purchase type <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Capital bills can register their lines as fixed assets; service bills are plain expenses." />
                </div>
                <Select
                    id="cp-type"
                    :model-value="form.type"
                    :options="typeOptions"
                    :aria-describedby="form.errors.type ? 'cp-type-error' : undefined"
                    @update:model-value="(v) => (form.type = v)"
                />
                <p v-if="form.errors.type" id="cp-type-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.type }}</p>
            </div>
            <div v-if="hasProjects">
                <div class="mb-1 flex items-center gap-1">
                    <Label for="cp-project">Project</Label>
                    <InfoTip text="Optional. Tags every ledger line of this bill with the project." />
                </div>
                <Select
                    id="cp-project"
                    :model-value="form.project_id ?? noProjectValue"
                    :options="projectOptions"
                    :aria-describedby="form.errors.project_id ? 'cp-project-error' : undefined"
                    @update:model-value="(v) => (form.project_id = v === noProjectValue ? null : v)"
                />
                <p v-if="form.errors.project_id" id="cp-project-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.project_id }}</p>
            </div>
            <div v-if="showBranchPicker">
                <BranchSelect v-model="branchId" :options="branchOptions" :error="form.errors.branch_id" />
            </div>
        </div>
    </Card>
</template>
