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
    suppliers: {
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
useLayoutChrome('Suppliers');

// Area filter: the list is fully loaded, so it narrows client-side.
const areaFilter = ref('');

const visibleSuppliers = computed(() => {
    if (areaFilter.value === '') return props.suppliers;
    if (areaFilter.value === 'none') return props.suppliers.filter((row) => !row.area_id);

    return props.suppliers.filter((row) => String(row.area_id) === areaFilter.value);
});

const bulk = usePartyAreaBulk({
    url: '/suppliers/assign-area',
    noun: 'supplier',
    rows: visibleSuppliers,
    areas: toRef(props, 'areas'),
});

// A selection made under one filter must not silently carry over to another.
watch(areaFilter, () => bulk.clear());

// Flash status is watched (not just read on mount) because create/edit/delete
// all redirect back to this same route + component, which Inertia re-renders
// in place without an onMounted re-run. The flash object (fresh on every
// visit) is watched rather than the string so "Add another" saves in a row,
// which flash the same "Supplier added." text, each still toast.
watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.status) toast({ message: flash.status, variant: 'success' });
    },
    { immediate: true },
);

// destroy() refuses a combined (customer + supplier) party with a `supplier`
// error that no form field owns. Watching the errors bag (a fresh object on
// every visit) rather than the string means a repeated refusal still toasts.
watch(
    () => page.props.errors,
    (bag) => {
        if (bag?.supplier) toast({ message: bag.supplier, variant: 'danger' });
    },
);

const modalOpen = ref(false);
const editing = ref(null);
// "Add another" (create modal only): keep the modal open on a blank form after
// each save. Remembered in this browser, so it survives closing the modal and
// the page remounting.
const addAnother = useAddAnotherPreference('daykhata.supplier.addAnother');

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
    importForm.post('/suppliers/import', { forceFormData: true });
}

const form = useForm({
    name: '',
    address: '',
    mobile_no: '',
    email: '',
    tpin: '',
    area_id: null,
    // Drives the default state of the PAN / non-VAT toggle on a purchase
    // against this supplier: an unregistered supplier cannot issue a VAT
    // bill, so claiming VAT credit on their bill would be a false claim.
    // New suppliers open as registered, matching the column default.
    is_vat_registered: true,
    also_customer: false,
    was_combined: false,
    confirm_both_duplicate: false,
});

// Linking to a customer needs customers.create; unlinking a combined party
// needs customers.delete.
const showBothToggle = computed(() => {
    if (editing.value) {
        return editing.value.account?.is_combined_party ? can('customers.delete') : can('customers.create');
    }

    return can('customers.create');
});

// The toggle fields are only sent when the toggle is shown: an absent field
// means "no change" on the server.
form.transform((data) => {
    if (showBothToggle.value) return data;

    const rest = { ...data };
    delete rest.also_customer;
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

function openEdit(supplier) {
    editing.value = supplier;
    form.clearErrors();
    form.name = supplier.name ?? '';
    form.address = supplier.address ?? '';
    form.mobile_no = supplier.mobile_no ?? '';
    form.email = supplier.email ?? '';
    form.tpin = supplier.tpin ?? '';
    form.area_id = supplier.area_id ?? null;
    // Rows written before this column existed read back as true (the column
    // default), which is the behaviour those suppliers already had.
    form.is_vat_registered = supplier.is_vat_registered ?? true;
    form.also_customer = Boolean(supplier.account?.is_combined_party);
    form.was_combined = Boolean(supplier.account?.is_combined_party);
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
    if (errors.also_customer && editing.value?.account?.is_combined_party) {
        form.also_customer = true;
    }
}

// After a create saved with "Add another" ticked: blank form, modal stays open.
function resetForNextSupplier() {
    form.reset();
    form.was_combined = false;
    form.clearErrors();
    nextTick(() => document.getElementById('name')?.focus());
}

function submit() {
    if (editing.value) {
        form.put(`/suppliers/${editing.value.id}`, { onSuccess: closeModal, onError: onSubmitError });
    } else if (addAnother.value) {
        // preserveState keeps this page (and its open modal) mounted across the redirect.
        form.post('/suppliers', { preserveState: true, preserveScroll: true, onSuccess: resetForNextSupplier, onError: onSubmitError });
    } else {
        form.post('/suppliers', { onSuccess: closeModal, onError: onSubmitError });
    }
}

async function destroySupplier(supplier) {
    if (!(await confirm({ message: `Delete supplier "${supplier.name}"? This cannot be undone, and it will be refused if the supplier already has purchases or ledger entries.`, tone: 'danger', confirmLabel: 'Delete supplier' }))) return;
    // A `supplier` refusal is already toasted by the errors-bag watcher above;
    // this handler covers any other error key so nothing fails silently.
    router.delete(`/suppliers/${supplier.id}`, {
        onError: (errors) => {
            if (errors.supplier) return;
            toast({ message: Object.values(errors)[0] ?? 'Could not delete the supplier.', variant: 'danger' });
        },
    });
}

// Merge with a customer: both permissions are needed because the merge edits
// both party records, and accounts.delete because one ledger account is retired.
// Combined parties (already one ledger) cannot merge again.
const mergeOpen = ref(false);
const mergeParty = ref(null);
const canMerge = (row) => can('customers.edit') && can('suppliers.edit') && can('accounts.delete') && !row.account?.is_combined_party;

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

const columns = [
    ...(can('suppliers.edit') ? [bulk.selectionColumn()] : []),
    {
        accessorKey: 'name',
        header: 'Supplier name',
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
        id: 'is_vat_registered',
        header: 'VAT Reg.',
        numeric: false,
        // Rows written before this column existed read back as true, the
        // behaviour they already had.
        cell: ({ row }) => (row.original.is_vat_registered === false ? 'No (PAN)' : 'Yes'),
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
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) =>
            can('suppliers.edit') || can('suppliers.delete')
                ? h(RowActions, {
                      canEdit: can('suppliers.edit'),
                      canDelete: can('suppliers.delete') && !row.original.account?.is_combined_party,
                      onEdit: () => openEdit(row.original),
                      onDelete: () => destroySupplier(row.original),
                      moreLabel: 'Merge with a customer',
                  }, canMerge(row.original)
                      ? {
                            more: () => [
                                h(DropdownMenuItem, { key: 'merge', onSelect: () => openMerge(row.original) }, () => [
                                    h(Merge, { class: 'size-3.5', 'aria-hidden': 'true' }),
                                    'Merge with a customer',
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
        <PageHeader title="Suppliers" description="People and businesses you buy from. Each supplier gets its own ledger account, so you can track what you owe them.">
            <Button v-if="can('suppliers.create')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New supplier
            </Button>
        </PageHeader>

        <Card variant="panel" class="bg-white">
            <div v-if="suppliers.length > 0 || can('suppliers.import')" class="mb-3 flex flex-wrap items-end justify-between gap-2">
                <AreaFilterBar v-if="suppliers.length > 0" v-model:area="areaFilter" :areas="areas" :show-group="false" id-prefix="supplier-list" />
                <div v-if="can('suppliers.import')" class="ml-auto flex items-center gap-2">
                    <Button variant="secondary" tone="neutral" type="button" @click="openImport">
                        <Upload class="size-4" />
                        Bulk import
                    </Button>
                </div>
            </div>

            <div v-if="suppliers.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No suppliers yet</p>
                <p class="text-xs text-text-muted">Use New supplier to add one, or Bulk import to upload a CSV.</p>
                <Button v-if="can('suppliers.create')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New supplier
                </Button>
            </div>
            <template v-else>
                <PartyAreaBulkBar
                    v-if="can('suppliers.edit')"
                    v-model:target-area-id="bulk.targetAreaId.value"
                    :count="bulk.selectedIds.value.length"
                    noun="supplier"
                    :areas="areas"
                    :applying="bulk.applying.value"
                    @apply="bulk.apply()"
                    @clear-area="bulk.apply(null)"
                    @clear="bulk.clear"
                />
                <DataTable
                    :columns="columns"
                    :data="visibleSuppliers"
                    :page-size="10"
                    :empty-message="areaFilter ? 'No suppliers in this area' : 'No suppliers'"
                />
            </template>
        </Card>

        <Modal :open="modalOpen" :title="editing ? 'Edit supplier' : 'New supplier'" @update:open="onModalOpenChange">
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
                    id="supplier-area"
                    v-model="form.area_id"
                    :areas="areas"
                    :error="form.errors.area_id"
                    help="Lets you filter and group the Creditors and ageing reports by area."
                />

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
                        <InfoTip text="Taxpayer PIN (PAN/VAT number) printed on the supplier's bills." />
                    </div>
                    <Input id="tpin" v-model="form.tpin" type="text" placeholder="e.g. 123456789" />
                    <p v-if="form.errors.tpin" class="mt-1 text-sm text-danger">{{ form.errors.tpin }}</p>
                </div>

                <div>
                    <div class="flex items-center gap-2">
                        <input
                            id="is_vat_registered"
                            v-model="form.is_vat_registered"
                            type="checkbox"
                            class="size-4 border-[1.5px] border-border"
                        />
                        <label for="is_vat_registered" class="text-sm font-semibold text-text-base">VAT registered</label>
                        <InfoTip text="Unticked, a purchase from this supplier opens as a PAN bill with no VAT." />
                    </div>
                    <p v-if="form.errors.is_vat_registered" class="mt-1 text-sm text-danger">{{ form.errors.is_vat_registered }}</p>
                </div>

                <BothPartyToggle
                    v-if="showBothToggle"
                    id="also_customer"
                    v-model="form.also_customer"
                    label="Also a customer"
                    :hint="bothToggleHint"
                    :error="form.errors.also_customer"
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
                    {{ form.processing ? 'Saving...' : editing ? 'Save changes' : 'Save supplier' }}
                </Button>
            </template>
        </Modal>

        <Modal :open="importModalOpen" title="Bulk import suppliers" @update:open="onImportModalOpenChange">
            <div v-if="!importResult" class="flex flex-col gap-4">
                <p class="text-[13px] text-text-muted">
                    Download the template, fill in one supplier per row, then upload the completed CSV file. Rows
                    with a missing name, an invalid email, or a mobile number already in use (or repeated in the
                    file) are skipped and reported after import. The optional "area" column must name an area that
                    already exists (see Areas); leave it blank for no area, and a row naming an unknown area is skipped.
                    The optional "vat_registered" column takes Yes/No (or VAT/PAN); leave it blank for VAT
                    registered, and a row with any other value is skipped.
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <a
                        href="/suppliers/import/sample-excel"
                        class="inline-flex items-center gap-1.5 rounded border border-primary bg-primary px-3 py-1.5 text-[12.5px] font-bold text-white shadow-sm hover:bg-primary/90 transition-colors"
                    >
                        Download Sample Excel (.xlsx)
                    </a>
                    <a
                        href="/suppliers/import/template"
                        class="inline-flex items-center gap-1.5 text-[12.5px] font-bold text-text-muted hover:text-primary hover:underline"
                    >
                        Download CSV template
                    </a>
                </div>
                <div>
                    <Label for="supplier-import-file" class="mb-1">
                        Excel or CSV file <span class="text-danger">*</span>
                    </Label>
                    <input
                        id="supplier-import-file"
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

        <MergePartyModal :open="mergeOpen" type="supplier" :party="mergeParty" @close="mergeOpen = false" />
    </div>
</template>
