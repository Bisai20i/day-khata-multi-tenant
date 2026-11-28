<script setup>
import { computed } from 'vue';
import Card from '@/components/ui/Card.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchSelect from '@/components/branch/BranchSelect.vue';

// Customer / date / store / project of a capital sale - the same card pattern
// as SaleCreateCustomerCard and QuotationCreateHeaderCard (labelled fields,
// InfoTip hints, ids linked with for=, role="alert" errors). The customer is
// only required for a credit or partial sale; `customerRequired` says so.
// The branch picker (a multi-branch company only) sits here: it decides where
// the sale is billed and which stores the Store dropdown offers.
const props = defineProps({
    form: { type: Object, required: true },
    customers: { type: Array, default: () => [] },
    // Store dropdown options ({ value, label }), already limited to the branch.
    storeOptions: { type: Array, default: () => [] },
    // Active projects ({ id, code, name }); empty hides the project picker.
    projects: { type: Array, default: () => [] },
    customerRequired: { type: Boolean, default: false },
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
        metaClass: c.is_combined ? 'text-primary' : undefined,
    })),
);

// reka-ui's Select cannot hold an empty value, so "no project" is a
// sentinel option, stored back as null.
const NO_PROJECT = 'none';
const projectOptions = computed(() => [
    { value: NO_PROJECT, label: 'No project' },
    ...props.projects.map((project) => ({
        value: project.id,
        label: project.code ? `${project.code} - ${project.name}` : project.name,
    })),
]);
</script>

<template>
    <Card variant="panel" class="!p-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="capital-sale-customer">
                        Customer <span v-if="customerRequired" class="text-danger" aria-hidden="true">*</span>
                    </Label>
                    <InfoTip text="Optional for a cash or bank sale. Required when the sale is on credit or part-paid, because the balance goes on the customer's account." />
                </div>
                <Combobox
                    id="capital-sale-customer"
                    :model-value="form.customer_id"
                    :options="customerOptions"
                    placeholder="Optional unless credit/partial"
                    :aria-describedby="form.errors.customer_id ? 'capital-sale-customer-error' : undefined"
                    @update:model-value="(v) => (form.customer_id = v)"
                />
                <p v-if="form.errors.customer_id" id="capital-sale-customer-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.customer_id }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="capital-sale-date">Sale date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                    <InfoTip text="Bikram Sambat (Nepali) date of the sale." />
                </div>
                <NepaliDateInput id="capital-sale-date" v-model="form.date" required :aria-describedby="form.errors.date ? 'capital-sale-date-error' : undefined" />
                <p v-if="form.errors.date" id="capital-sale-date-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.date }}</p>
            </div>
            <div>
                <div class="mb-1 flex items-center gap-1">
                    <Label for="capital-sale-store">Store</Label>
                    <InfoTip text="Leave blank to use the default store." />
                </div>
                <Combobox
                    id="capital-sale-store"
                    :model-value="form.store_id"
                    :options="storeOptions"
                    placeholder="Default store"
                    :aria-describedby="form.errors.store_id ? 'capital-sale-store-error' : undefined"
                    @update:model-value="(v) => (form.store_id = v)"
                />
                <p v-if="form.errors.store_id" id="capital-sale-store-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.store_id }}</p>
            </div>
            <div v-if="showBranchPicker">
                <BranchSelect v-model="branchId" :options="branchOptions" :error="form.errors.branch_id" />
            </div>
            <div v-if="projects.length > 0">
                <div class="mb-1 flex items-center gap-1">
                    <Label for="capital-sale-project">Project</Label>
                    <InfoTip text="Optional. Tags every ledger line of this sale with the project." />
                </div>
                <Select
                    id="capital-sale-project"
                    :model-value="form.project_id ?? NO_PROJECT"
                    :options="projectOptions"
                    :aria-describedby="form.errors.project_id ? 'capital-sale-project-error' : undefined"
                    @update:model-value="(v) => (form.project_id = v === NO_PROJECT ? null : v)"
                />
                <p v-if="form.errors.project_id" id="capital-sale-project-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.project_id }}</p>
            </div>
        </div>
    </Card>
</template>
