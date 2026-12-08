<script setup>
import { computed, h, nextTick, ref, toRef, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import { Merge, Plus, Upload } from '@lucide/vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Modal from '@/components/ui/Modal.vue';
import DataTable from '@/components/ui/DataTable.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import RowActions from '@/components/ui/RowActions.vue';
import Label from '@/components/ui/Label.vue';
import Select from '@/components/ui/Select.vue';
import AreaFilterBar from '@/components/parties/AreaFilterBar.vue';
import AreaSelect from '@/components/parties/AreaSelect.vue';
import PartyAreaBulkBar from '@/components/parties/PartyAreaBulkBar.vue';
import MergePartyModal from '@/components/parties/MergePartyModal.vue';
import BothPartyToggle from '@/components/parties/BothPartyToggle.vue';
import { usePartyAreaBulk } from '@/composables/usePartyAreaBulk';
import { useAddAnotherPreference } from '@/composables/useAddAnotherPreference';
import { useToast } from '@/composables/useToast';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';

defineOptions({ layout: AppLayout });

const props = defineProps({
    customers: {
        type: Array,
        default: () => [],
    },
    areas: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const { toast } = useToast();
const { confirm } = useConfirm();
const { can } = usePermissions();
useLayoutChrome('Customers');

// Area filter: the list is fully loaded, so it narrows client-side.
const areaFilter = ref('');

const visibleCustomers = computed(() => {
    if (areaFilter.value === '') return props.customers;
    if (areaFilter.value === 'none') return props.customers.filter((row) => !row.area_id);

    return props.customers.filter((row) => String(row.area_id) === areaFilter.value);
});

const bulk = usePartyAreaBulk({
    url: '/customers/assign-area',
    noun: 'customer',
    rows: visibleCustomers,
    areas: toRef(props, 'areas'),
    // The walk-in customer is a system default; it never belongs to an area.
    isSelectable: (row) => !row.is_walk_in,
});

// A selection made under one filter must not silently carry over to another.
watch(areaFilter, () => bulk.clear());

// Flash status is watched (not just read on mount) because create/edit/delete
// all redirect back to this same route + component, which Inertia re-renders
// in place without an onMounted re-run. The flash object (fresh on every
// visit) is watched rather than the string so "Add another" saves in a row,
// which flash the same "Customer added." text, each still toast.
watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.status) toast({ message: flash.status, variant: 'success' });
    },
    { immediate: true },
);

// destroy() refuses a combined (customer + supplier) party with a `customer`
// error that no form field owns. Watching the errors bag (a fresh object on
// every visit) rather than the string means a repeated refusal still toasts.
watch(
    () => page.props.errors,
    (bag) => {
        if (bag?.customer) toast({ message: bag.customer, variant: 'danger' });
    },
);

const modalOpen = ref(false);
const editing = ref(null);
// "Add another" (create modal only): keep the modal open on a blank form after
// each save. Remembered in this browser, so it survives closing the modal and
// the page remounting.
const addAnother = useAddAnotherPreference('daykhata.customer.addAnother');

const importModalOpen = ref(false);
const importForm = useForm({ file: null });
const importResult = ref(null);

// Same flash-watch reasoning as flash.status above: the import submit
// redirects back to this same route + component instead of navigating away.
watch(
    () => page.props.flash?.importResult,
    (result) => {
        if (result) importResult.value = result;
    },
);

function openImport() {
    importForm.reset();
    importForm.clearErrors();
    importResult.value = null;
    importModalOpen.value = true;
}

function closeImportModal() {
    importModalOpen.value = false;
    importForm.reset();
    importForm.clearErrors();
    importResult.value = null;
}

function onImportModalOpenChange(value) {
    if (value) {
        importModalOpen.value = true;
    } else {
        closeImportModal();
    }
}

function onImportFileChange(event) {
    importForm.file = event.target.files[0] ?? null;
}

function submitImport() {
    importForm.post('/customers/import', { forceFormData: true });
}

const form = useForm({
    name: '',
    address: '',
    mobile_no: '',
    email: '',
    tpin: '',
    citizenship: '',
    area_id: null,
    invoicing_mode: null,
    also_supplier: false,
    was_combined: false,
    confirm_both_duplicate: false,
});

// Linking to a supplier needs suppliers.create; unlinking a combined party
// needs suppliers.delete. The walk-in customer can never be combined.
const showBothToggle = computed(() => {
    if (editing.value) {
        if (editing.value.is_walk_in) return false;

        return editing.value.account?.is_combined_party ? can('suppliers.delete') : can('suppliers.create');
    }

    return can('suppliers.create');
});

// The toggle fields are only sent when the toggle is shown: an absent field
// means "no change" on the server.
form.transform((data) => {
    if (showBothToggle.value) return data;

    const rest = { ...data };
    delete rest.also_supplier;
    delete rest.was_combined;
    delete rest.confirm_both_duplicate;

    return rest;
});

const bothToggleHint = computed(() =>
    editing.value?.account?.is_combined_party
        ? 'Unticking removes this party from the other list. It is refused if the other side has transactions.'
        : null,
);

// A duplicate confirmation only covers the name/TPIN it was given for.
watch(
    () => [form.name, form.tpin],
    () => {
        form.confirm_both_duplicate = false;
        form.clearErrors('both_duplicate');
    },
);

function confirmBothDuplicate() {
    form.confirm_both_duplicate = true;
    submit();
}

function openCreate() {
    editing.value = null;
    form.reset();
    form.was_combined = false;
    form.clearErrors();
    modalOpen.value = true;
}

function openEdit(customer) {
    editing.value = customer;
    form.clearErrors();
    form.name = customer.name ?? '';
    form.address = customer.address ?? '';
    form.mobile_no = customer.mobile_no ?? '';
    form.email = customer.email ?? '';
    form.tpin = customer.tpin ?? '';
    form.citizenship = customer.citizenship ?? '';
    form.area_id = customer.area_id ?? null;
    form.invoicing_mode = customer.invoicing_mode ?? null;
    form.also_supplier = Boolean(customer.account?.is_combined_party);
    form.was_combined = Boolean(customer.account?.is_combined_party);
    form.confirm_both_duplicate = false;
    modalOpen.value = true;
}

function closeModal() {
    modalOpen.value = false;
    editing.value = null;
    form.reset();
    form.clearErrors();
}

function onModalOpenChange(value) {
    if (value) {
        modalOpen.value = true;
    } else {
        closeModal();
    }
}

// A refused unlink leaves the party combined, so the checkbox goes back to ticked.
function onSubmitError(errors) {
    if (errors.also_supplier && editing.value?.account?.is_combined_party) {
        form.also_supplier = true;
    }
}

// After a create saved with "Add another" ticked: blank form, modal stays open.
function resetForNextCustomer() {
    form.reset();
    form.was_combined = false;
    form.clearErrors();
    nextTick(() => document.getElementById('name')?.focus());
}

function submit() {
    if (editing.value) {
        form.put(`/customers/${editing.value.id}`, { onSuccess: closeModal, onError: onSubmitError });
    } else if (addAnother.value) {
        // preserveState keeps this page (and its open modal) mounted across the redirect.
        form.post('/customers', { preserveState: true, preserveScroll: true, onSuccess: resetForNextCustomer, onError: onSubmitError });
    } else {
        form.post('/customers', { onSuccess: closeModal, onError: onSubmitError });
    }
}

async function destroyCustomer(customer) {
    if (!(await confirm({ message: `Delete customer "${customer.name}"? This cannot be undone, and it will be refused if the customer already has sales or ledger entries.`, tone: 'danger', confirmLabel: 'Delete customer' }))) return;
    router.delete(`/customers/${customer.id}`);
}

// Merge with a supplier: both permissions are needed because the merge edits
// both party records, and accounts.delete because one ledger account is retired.
// Combined parties (already one ledger) cannot merge again.
const mergeOpen = ref(false);
const mergeParty = ref(null);
const canMerge = (row) => can('customers.edit') && can('suppliers.edit') && can('accounts.delete') && !row.account?.is_combined_party && !row.is_walk_in;

// Called from a row's "More" dropdown item. The dropdown is modal (it sets
// body pointer-events:none and returns focus to its trigger as it closes), so
// the dialog is opened only once the menu has unmounted: mounting the dialog
// in the same tick could capture the dropdown's "none" as the body's original
// pointer-events and leave the page unclickable after the dialog closes.
function openMerge(row) {
    if (mergeOpen.value) return;

    mergeParty.value = { id: row.id, name: row.name, mobile_no: row.mobile_no ?? null };
    nextTick(() => setTimeout(() => { mergeOpen.value = true; }, 0));
}

const invoicingModeOptions = [
    { value: 'default', label: 'Company Default' },
    { value: 'full', label: 'Full Tax Invoice (VAT)' },
    { value: 'abbreviated', label: 'Abbreviated Tax Invoice (ABIT)' },
    { value: 'both', label: 'Full Tax + ABIT' },
];

const invoicingModeValue = computed({
    get: () => form.invoicing_mode ?? 'default',
    set: (value) => {
        form.invoicing_mode = value === 'default' ? null : value;
    },
});

const invoicingModeLabels = {
    full: 'Full Tax',
    abbreviated: 'ABIT',
    both: 'Full + ABIT',
};

const columns = [
    ...(can('customers.edit') ? [bulk.selectionColumn()] : []),
    {
        accessorKey: 'name',
        header: 'Customer name',
        numeric: false,
        cell: ({ row }) =>
            row.original.account?.is_combined_party
                ? h('span', { class: 'inline-flex items-center gap-2' }, [
                      row.original.name,
                      h('span', { class: 'bg-primary-tint px-1.5 py-0.5 text-[10.5px] font-bold uppercase text-primary', title: 'Both a customer and a supplier, with one ledger' }, 'Both'),
                  ])
                : row.original.name,
    },
    {
        accessorKey: 'mobile_no',
        header: 'Mobile no.',
        numeric: false,
        cell: ({ row }) => row.original.mobile_no ?? '-',
    },
    {
        accessorKey: 'email',
        header: 'Email',
        numeric: false,
        cell: ({ row }) => row.original.email ?? '-',
    },
    {
        accessorKey: 'tpin',
        header: 'TPIN',
        numeric: false,
        cell: ({ row }) => row.original.tpin ?? '-',
    },
    {
        id: 'area',
        header: 'Area',
        numeric: false,
        cell: ({ row }) => row.original.area?.name ?? '-',
    },
    {
        id: 'ledger_code',
        header: 'Ledger code',
        numeric: false,
        cell: ({ row }) => row.original.account?.code ?? '-',
    },
    {
        id: 'invoicing_mode',
        header: 'Invoicing',
        numeric: false,
        cell: ({ row }) => {
            const mode = row.original.invoicing_mode;
            if (!mode || !invoicingModeLabels[mode]) return '-';

            return h(
                'span',
                { class: 'bg-primary-tint px-1.5 py-0.5 text-[10.5px] font-bold uppercase text-primary' },
                invoicingModeLabels[mode],
            );
        },
    },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        // The walk-in customer (CustomerController::destroy() also refuses
        // this server-side) has no delete action at all, rather than one
        // that always fails.
        cell: ({ row }) =>
            can('customers.edit') || can('customers.delete')
                ? h(RowActions, {
                      canEdit: can('customers.edit'),
                      canDelete: can('customers.delete') && !row.original.is_walk_in && !row.original.account?.is_combined_party,
                      onEdit: () => openEdit(row.original),
                      onDelete: () => destroyCustomer(row.original),
                      moreLabel: 'Merge with a supplier',
                  }, canMerge(row.original)
                      ? {
                            more: () => [
                                h(DropdownMenuItem, { key: 'merge', onSelect: () => openMerge(row.original) }, () => [
                                    h(Merge, { class: 'size-3.5', 'aria-hidden': 'true' }),
                                    'Merge with a supplier',
                                ]),
                            ],
                        }
                      : undefined)
                : null,
    },
];
</script>

<template>
    <div>
        <PageHeader title="Customers" description="People and businesses you sell to. Each customer gets its own ledger account, so you can track what they owe you.">
            <Button v-if="can('customers.create')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New customer
            </Button>
        </PageHeader>

        <Card variant="panel" class="bg-white">
            <div v-if="customers.length > 0 || can('customers.import')" class="mb-3 flex flex-wrap items-end justify-between gap-2">
                <AreaFilterBar v-if="customers.length > 0" v-model:area="areaFilter" :areas="areas" :show-group="false" id-prefix="customer-list" />
                <div v-if="can('customers.import')" class="ml-auto flex items-center gap-2">
                    <Button variant="secondary" tone="neutral" type="button" @click="openImport">
                        <Upload class="size-4" />
                        Bulk import
                    </Button>
                </div>
            </div>

            <div v-if="customers.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No customers yet</p>
                <p class="text-xs text-text-muted">Use New customer to add one, or Bulk import to upload a CSV.</p>
                <Button v-if="can('customers.create')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New customer
                </Button>
            </div>
            <template v-else>
                <PartyAreaBulkBar
                    v-if="can('customers.edit')"
                    v-model:target-area-id="bulk.targetAreaId.value"
                    :count="bulk.selectedIds.value.length"
                    noun="customer"
                    :areas="areas"
                    :applying="bulk.applying.value"
                    @apply="bulk.apply()"
                    @clear-area="bulk.apply(null)"
                    @clear="bulk.clear"
                />
                <DataTable
                    :columns="columns"
                    :data="visibleCustomers"
                    :page-size="10"
                    :empty-message="areaFilter ? 'No customers in this area' : 'No customers'"
                />
            </template>
        </Card>

        <Modal :open="modalOpen" :title="editing ? 'Edit customer' : 'New customer'" @update:open="onModalOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div>
                    <Label for="name" class="mb-1">Name <span class="text-danger">*</span></Label>
                    <Input id="name" v-model="form.name" type="text" placeholder="e.g. Ram Sharma" required />
                    <p v-if="form.errors.name" class="mt-1 text-sm text-danger">{{ form.errors.name }}</p>
                </div>

                <div>
                    <Label for="address" class="mb-1">Address</Label>
                    <Input id="address" v-model="form.address" type="text" placeholder="e.g. Kathmandu-10" />
                    <p v-if="form.errors.address" class="mt-1 text-sm text-danger">{{ form.errors.address }}</p>
                </div>

                <AreaSelect
                    v-if="!editing?.is_walk_in"
                    id="customer-area"
                    v-model="form.area_id"
                    :areas="areas"
                    :error="form.errors.area_id"
                    help="Lets you filter and group the Debtors and ageing reports by area."
                />

                <div v-if="!editing?.is_walk_in">
                    <Label for="customer-invoicing-mode" class="mb-1">Invoicing mode</Label>
                    <Select id="customer-invoicing-mode" v-model="invoicingModeValue" :options="invoicingModeOptions" />
                    <p v-if="form.errors.invoicing_mode" class="mt-1 text-sm text-danger">{{ form.errors.invoicing_mode }}</p>
                </div>

                <div>
                    <Label for="mobile_no" class="mb-1">Mobile No</Label>
                    <Input id="mobile_no" v-model="form.mobile_no" type="text" placeholder="98XXXXXXXX" />
                    <p v-if="form.errors.mobile_no" class="mt-1 text-sm text-danger">{{ form.errors.mobile_no }}</p>
                </div>

                <div>
                    <Label for="email" class="mb-1">Email</Label>
                    <Input id="email" v-model="form.email" type="email" placeholder="name@example.com" />
                    <p v-if="form.errors.email" class="mt-1 text-sm text-danger">{{ form.errors.email }}</p>
                </div>

                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="tpin">TPIN</Label>
                        <InfoTip text="Taxpayer PIN (PAN/VAT number). Needed only if the customer wants a tax invoice." />
                    </div>
                    <Input id="tpin" v-model="form.tpin" type="text" placeholder="e.g. 123456789" />
                    <p v-if="form.errors.tpin" class="mt-1 text-sm text-danger">{{ form.errors.tpin }}</p>
                </div>

                <div>
                    <Label for="citizenship" class="mb-1">Citizenship</Label>
                    <Input id="citizenship" v-model="form.citizenship" type="text" placeholder="Citizenship number" />
                    <p v-if="form.errors.citizenship" class="mt-1 text-sm text-danger">{{ form.errors.citizenship }}</p>
                </div>

                <BothPartyToggle
                    v-if="showBothToggle"
                    id="also_supplier"
                    v-model="form.also_supplier"
                    label="Also a supplier"
                    :hint="bothToggleHint"
                    :error="form.errors.also_supplier"
                    :duplicate-warning="form.errors.both_duplicate"
                    :disabled="form.processing"
                    @confirm-duplicate="confirmBothDuplicate"
                />
            </form>

            <template #footer>
                <label v-if="!editing" class="mr-auto flex cursor-pointer items-center gap-2 text-sm font-semibold text-text-base">
                    <input v-model="addAnother" type="checkbox" class="size-4 border-[1.5px] border-border" :disabled="form.processing" />
                    Add another
                </label>
                <Button variant="secondary" tone="neutral" type="button" @click="closeModal">Cancel</Button>
                <Button variant="primary" tone="purple" type="button" :disabled="form.processing" @click="submit">
                    {{ form.processing ? 'Saving...' : editing ? 'Save changes' : 'Save customer' }}
                </Button>
            </template>
        </Modal>

        <Modal :open="importModalOpen" title="Bulk import customers" @update:open="onImportModalOpenChange">
            <div v-if="!importResult" class="flex flex-col gap-4">
                <p class="text-[13px] text-text-muted">
                    Download the template, fill in one customer per row, then upload the completed CSV file. Rows
                    with a missing name, an invalid email, or a mobile number already in use (or repeated in the
                    file) are skipped and reported after import. The optional "area" column must name an area that
                    already exists (see Areas); leave it blank for no area, and a row naming an unknown area is skipped.
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <a
                        href="/customers/import/sample-excel"
                        class="inline-flex items-center gap-1.5 rounded border border-primary bg-primary px-3 py-1.5 text-[12.5px] font-bold text-white shadow-sm hover:bg-primary/90 transition-colors"
                    >
                        Download Sample Excel (.xlsx)
                    </a>
                    <a
                        href="/customers/import/template"
                        class="inline-flex items-center gap-1.5 text-[12.5px] font-bold text-text-muted hover:text-primary hover:underline"
                    >
                        Download CSV template
                    </a>
                </div>
                <div>
                    <Label for="customer-import-file" class="mb-1">
                        Excel or CSV file <span class="text-danger">*</span>
                    </Label>
                    <input
                        id="customer-import-file"
                        type="file"
                        accept=".csv,.xlsx,.xls,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        class="w-full border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-[13px] text-text-base outline-none file:mr-3 file:cursor-pointer file:border-0 file:bg-primary-tint file:px-3 file:py-1.5 file:text-[12px] file:font-bold file:text-primary"
                        @change="onImportFileChange"
                    />
                    <p v-if="importForm.errors.file" class="mt-1 text-sm text-danger">{{ importForm.errors.file }}</p>
                </div>
            </div>

            <div v-else class="flex flex-col gap-4">
                <p class="text-[13px] font-semibold text-text-base">
                    Imported {{ importResult.imported }} of {{ importResult.imported + importResult.skipped.length }} row(s).
                </p>
                <div v-if="importResult.skipped.length" class="max-h-64 overflow-auto border-[1.5px] border-border">
                    <table class="w-full text-left text-[12px]">
                        <thead class="bg-bg-subtle">
                            <tr>
                                <th class="px-2 py-1.5">Row</th>
                                <th class="px-2 py-1.5">Name</th>
                                <th class="px-2 py-1.5">Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in importResult.skipped" :key="item.row" class="border-t border-border">
                                <td class="px-2 py-1.5">{{ item.row }}</td>
                                <td class="px-2 py-1.5">{{ item.name || '-' }}</td>
                                <td class="px-2 py-1.5">{{ item.reason }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <template #footer>
                <template v-if="!importResult">
                    <Button variant="secondary" tone="neutral" type="button" @click="closeImportModal">Cancel</Button>
                    <Button
                        variant="primary"
                        tone="purple"
                        type="button"
                        :loading="importForm.processing"
                        :disabled="importForm.processing || !importForm.file"
                        @click="submitImport"
                    >
                        Import
                    </Button>
                </template>
                <template v-else>
                    <Button variant="primary" tone="purple" type="button" @click="closeImportModal">Done</Button>
                </template>
            </template>
        </Modal>

        <MergePartyModal :open="mergeOpen" type="customer" :party="mergeParty" @close="mergeOpen = false" />
    </div>
</template>
