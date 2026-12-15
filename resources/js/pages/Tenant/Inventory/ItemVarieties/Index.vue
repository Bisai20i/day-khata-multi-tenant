<script setup>
import { computed, h, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import DataTable from '@/components/ui/DataTable.vue';
import Modal from '@/components/ui/Modal.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import RowActions from '@/components/ui/RowActions.vue';
import Label from '@/components/ui/Label.vue';
import { useToast } from '@/composables/useToast';
import { formatMoney } from '@/lib/money';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';

defineOptions({ layout: AppLayout });

const props = defineProps({
    varieties: {
        type: Array,
        default: () => [],
    },
    items: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const { toast } = useToast();
const { confirm } = useConfirm();
const { can } = usePermissions();
useLayoutChrome('Item Varieties');

// Create/edit/delete all redirect back to this same route/component - Inertia
// patches the already-mounted instance rather than remounting it, so a plain
// onMounted only ever catches the very first page load, not any subsequent
// in-place action. Watching the flash prop directly (with immediate: true to
// preserve the original on-load behavior) catches every update instead.
watch(
    () => page.props.flash?.status,
    (status) => {
        if (status) toast({ message: status, variant: 'success' });
    },
    { immediate: true },
);

const itemOptions = computed(() => props.items.map((item) => ({ value: item.id, label: item.name })));

const showModal = ref(false);
const editing = ref(null);

const form = useForm({
    item_id: '',
    name: '',
    sku_suffix: '',
    price_adjustment: 0,
    is_active: true,
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    showModal.value = true;
}

function openEdit(variety) {
    editing.value = variety;
    form.clearErrors();
    form.item_id = variety.item_id;
    form.name = variety.name;
    form.sku_suffix = variety.sku_suffix ?? '';
    form.price_adjustment = variety.price_adjustment;
    form.is_active = !!variety.is_active;
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    editing.value = null;
    form.reset();
    form.clearErrors();
}

function onModalOpenChange(value) {
    if (!value) closeModal();
}

function submit() {
    if (editing.value) {
        form.put(`/item-varieties/${editing.value.id}`, { onSuccess: closeModal });
    } else {
        form.post('/item-varieties', { onSuccess: closeModal });
    }
}

async function destroy(variety) {
    if (!(await confirm({ message: `Delete variety "${variety.name}"? Existing records that use it keep their history. This cannot be undone.`, tone: 'danger', confirmLabel: 'Delete variety' }))) return;
    router.delete(`/item-varieties/${variety.id}`, {
        onError: (errors) => toast({ message: errors.variety ?? Object.values(errors)[0] ?? 'Could not delete the variety.', variant: 'danger' }),
    });
}

const columns = [
    { accessorKey: 'name', header: 'Name' },
    {
        id: 'item',
        header: 'Item',
        numeric: false,
        cell: ({ row }) => row.original.item.name,
    },
    {
        id: 'sku_suffix',
        header: 'SKU suffix',
        numeric: false,
        cell: ({ row }) => row.original.sku_suffix ?? '-',
    },
    {
        id: 'price_adjustment',
        header: 'Price adjustment',
        numeric: true,
        cell: ({ row }) => formatMoney(row.original.price_adjustment),
    },
    {
        id: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) =>
            h(Badge, { variant: row.original.is_active ? 'success' : 'neutral', pill: true }, () =>
                row.original.is_active ? 'Active' : 'Inactive',
            ),
    },
    {
        id: 'actions',
        header: '',
        numeric: false,
        cell: ({ row }) =>
            can('item_varieties.manage')
                ? h(RowActions, {
                      onEdit: () => openEdit(row.original),
                      onDelete: () => destroy(row.original),
                  })
                : null,
    },
];
</script>

<template>
    <div>
        <PageHeader title="Item Varieties" description="Item varieties: sub-types of an item such as size or grade.">
            <Button v-if="can('item_varieties.manage')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New variety
            </Button>
        </PageHeader>

        <Card variant="panel" class="bg-white">
            <div v-if="varieties.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No varieties yet</p>
                <p v-if="can('item_varieties.manage')" class="text-xs text-text-muted">Create your first variety and it will be listed here.</p>
                <Button v-if="can('item_varieties.manage')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New variety
                </Button>
            </div>
            <DataTable v-else :columns="columns" :data="varieties" :page-size="10" empty-message="No varieties" />
        </Card>

        <Modal
            :open="showModal"
            :title="editing ? 'Edit variety' : 'New variety'"
            size="compact"
            @update:open="onModalOpenChange"
        >
            <form id="item-variety-form" class="flex flex-col gap-4" @submit.prevent="submit">
                <div>
                    <Label for="item_id" class="mb-1">Item <span class="text-danger">*</span></Label>
                    <Select id="item_id" v-model="form.item_id" :options="itemOptions" placeholder="Select item" />
                    <p v-if="form.errors.item_id" class="mt-1 text-sm text-danger">{{ form.errors.item_id }}</p>
                </div>

                <div>
                    <Label for="name" class="mb-1">Name <span class="text-danger">*</span></Label>
                    <Input id="name" v-model="form.name" type="text" placeholder="e.g. Red / Large" required />
                    <p v-if="form.errors.name" class="mt-1 text-sm text-danger">{{ form.errors.name }}</p>
                </div>

                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="sku_suffix">SKU Suffix</Label>
                        <InfoTip text="Short code appended to the item's SKU to identify this variety." />
                    </div>
                    <Input id="sku_suffix" v-model="form.sku_suffix" type="text" placeholder="e.g. RED-L" />
                    <p v-if="form.errors.sku_suffix" class="mt-1 text-sm text-danger">{{ form.errors.sku_suffix }}</p>
                </div>

                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="price_adjustment">
                            Price Adjustment
                        </Label>
                        <InfoTip text="Amount added to (or, if negative, subtracted from) the item's price for this variety." />
                    </div>
                    <Input id="price_adjustment" v-model="form.price_adjustment" type="number" step="0.01" placeholder="0.00" />
                    <p v-if="form.errors.price_adjustment" class="mt-1 text-sm text-danger">
                        {{ form.errors.price_adjustment }}
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <input id="is_active" v-model="form.is_active" type="checkbox" class="size-4 border-[1.5px] border-border" />
                    <label for="is_active" class="text-sm font-semibold text-text-base">Active</label>
                    <InfoTip text="Inactive entries are hidden from selection lists." />
                </div>
            </form>

            <template #footer>
                <Button variant="secondary" tone="neutral" type="button" @click="closeModal">Cancel</Button>
                <Button
                    variant="primary"
                    tone="purple"
                    type="submit"
                    form="item-variety-form"
                    :disabled="form.processing"
                >
                    {{ form.processing ? 'Saving...' : editing ? 'Save variety' : 'Create variety' }}
                </Button>
            </template>
        </Modal>
    </div>
</template>
