<script setup>
import { computed, h, onMounted, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Modal from '@/components/ui/Modal.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import DataTable from '@/components/ui/DataTable.vue';
import RowActions from '@/components/ui/RowActions.vue';
import Label from '@/components/ui/Label.vue';
import { useToast } from '@/composables/useToast';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';
import ChartOfAccountsTabs from '@/components/accounting/ChartOfAccountsTabs.vue';
import SimilarNameWarning from '@/components/accounting/SimilarNameWarning.vue';
import { chartNameEntries } from '@/lib/similarNames';

defineOptions({ layout: AppLayout });

const props = defineProps({
    groups: {
        type: Array,
        default: () => [],
    },
    subgroups: {
        type: Array,
        default: () => [],
    },
    // Names only, for the similar-name warning.
    accounts: {
        type: Array,
        default: () => [],
    },
});

const nameEntries = computed(() => chartNameEntries(props));

const page = usePage();
const { can } = usePermissions();
useLayoutChrome('Chart of Accounts');

const { toast } = useToast();
const { confirm } = useConfirm();

onMounted(() => {
    if (page.props.flash?.status) {
        toast({ message: page.props.flash.status, variant: 'success' });
    }
});

const groupOptions = computed(() =>
    props.groups.map((group) => ({
        value: group.id,
        label: group.account_head?.name ? `${group.account_head.name} › ${group.name}` : group.name,
    })),
);

const selectedGroupHead = computed(() => props.groups.find((g) => g.id === form.account_group_id)?.account_head?.name);

const showModal = ref(false);
const editing = ref(null);

const form = useForm({
    account_group_id: '',
    name: '',
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    showModal.value = true;
}

function openEdit(subgroup) {
    editing.value = subgroup;
    form.clearErrors();
    form.account_group_id = subgroup.account_group_id;
    form.name = subgroup.name;
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    form.reset();
    form.clearErrors();
    editing.value = null;
}

function onModalOpenChange(value) {
    if (value) {
        showModal.value = true;
    } else {
        closeModal();
    }
}

function submit() {
    if (editing.value) {
        form.put(`/account-subgroups/${editing.value.id}`, {
            onSuccess: () => {
                toast({ message: 'Account subgroup updated', variant: 'success' });
                closeModal();
            },
        });
    } else {
        form.post('/account-subgroups', {
            onSuccess: () => {
                toast({ message: 'Account subgroup created', variant: 'success' });
                closeModal();
            },
        });
    }
}

async function destroy(subgroup) {
    if (!(await confirm({ message: `Delete account subgroup "${subgroup.name}"? This cannot be undone, and it will be refused if accounts still use it.`, tone: 'danger', confirmLabel: 'Delete' }))) return;
    router.delete(`/account-subgroups/${subgroup.id}`, {
        preserveScroll: true,
        onSuccess: () => toast({ message: 'Account subgroup deleted', variant: 'success' }),
        onError: (errors) => toast({ message: errors.account_subgroup ?? Object.values(errors)[0] ?? 'Could not delete the subgroup.', variant: 'danger' }),
    });
}

const columns = [
    {
        id: 'sn',
        header: 'SN',
        numeric: false,
        cell: ({ row }) => h('span', { class: 'text-xs text-text-muted font-medium' }, String(row.index + 1)),
    },
    {
        id: 'head',
        header: 'Account Head',
        numeric: false,
        cell: ({ row }) => row.original.account_group?.account_head?.name ?? '-',
    },
    {
        id: 'group',
        header: 'Group',
        numeric: false,
        cell: ({ row }) => row.original.account_group?.name ?? '-',
    },
    { accessorKey: 'name', header: 'Subgroup' },
    {
        id: 'actions',
        header: '',
        numeric: false,
        // Gated by accounts.edit / accounts.delete server side, so the row
        // actions are hidden rather than left to fail with a 403.
        cell: ({ row }) =>
            can('accounts.edit') || can('accounts.delete')
                ? h(RowActions, {
                      canEdit: can('accounts.edit'),
                      canDelete: can('accounts.delete'),
                      onEdit: () => openEdit(row.original),
                      onDelete: () => destroy(row.original),
                  })
                : null,
    },
];
</script>

<template>
    <div>
        <PageHeader title="Chart of Accounts" description="Finer divisions inside an account group (for example Bank Accounts under Current Assets). Individual accounts are placed in a subgroup.">
            <Button v-if="can('accounts.create')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New subgroup
            </Button>
        </PageHeader>

        <ChartOfAccountsTabs current="subgroups" />

        <Card variant="panel" class="bg-white">
            <div v-if="subgroups.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No account subgroups yet</p>
                <p v-if="can('accounts.create')" class="text-xs text-text-muted">Add a subgroup under a group and it will be listed here.</p>
                <Button v-if="can('accounts.create')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New subgroup
                </Button>
            </div>
            <DataTable v-else :columns="columns" :data="subgroups" :page-size="10" empty-message="No account subgroups" />
        </Card>

        <Modal :open="showModal" :title="editing ? 'Edit Account Subgroup' : 'New Account Subgroup'" @update:open="onModalOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="account_group_id">Account group <span class="text-danger">*</span></Label>
                        <InfoTip text="The account group this subgroup sits under." />
                    </div>
                    <Select
                        id="account_group_id"
                        v-model="form.account_group_id"
                        :options="groupOptions"
                        placeholder="Select account group"
                    />
                    <p v-if="form.errors.account_group_id" class="mt-1 text-sm text-danger">{{ form.errors.account_group_id }}</p>
                </div>

                <div v-if="selectedGroupHead" class="border border-border bg-bg-subtle px-3 py-2 text-xs text-text-muted">
                    Account Head: <strong class="font-semibold text-text-strong">{{ selectedGroupHead }}</strong>
                </div>

                <div>
                    <Label for="name" class="mb-1">Name <span class="text-danger">*</span></Label>
                    <Input id="name" v-model="form.name" type="text" placeholder="e.g. Sundry Debtors" required />
                    <SimilarNameWarning
                        :name="form.processing ? '' : form.name"
                        :entries="nameEntries"
                        :exclude="editing && { type: 'Subgroup', id: editing.id }"
                    />
                    <p v-if="form.errors.name" class="mt-1 text-sm text-danger">{{ form.errors.name }}</p>
                </div>
            </form>

            <template #footer>
                <Button variant="secondary" tone="neutral" @click="closeModal">Cancel</Button>
                <Button variant="primary" tone="purple" :disabled="form.processing" @click="submit">
                    {{ editing ? 'Save changes' : 'Create subgroup' }}
                </Button>
            </template>
        </Modal>
    </div>
</template>
