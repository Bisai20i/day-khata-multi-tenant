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
    heads: {
        type: Array,
        default: () => [],
    },
    groups: {
        type: Array,
        default: () => [],
    },
    // Names only, for the similar-name warning.
    subgroups: {
        type: Array,
        default: () => [],
    },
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

const headOptions = computed(() => props.heads.map((head) => ({ value: head.id, label: head.name })));

const showModal = ref(false);
const editing = ref(null);

const form = useForm({
    account_head_id: '',
    name: '',
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    showModal.value = true;
}

function openEdit(group) {
    editing.value = group;
    form.clearErrors();
    form.account_head_id = group.account_head_id;
    form.name = group.name;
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
        form.put(`/account-groups/${editing.value.id}`, {
            onSuccess: () => {
                toast({ message: 'Account group updated', variant: 'success' });
                closeModal();
            },
        });
    } else {
        form.post('/account-groups', {
            onSuccess: () => {
                toast({ message: 'Account group created', variant: 'success' });
                closeModal();
            },
        });
    }
}

async function destroy(group) {
    if (!(await confirm({ message: `Delete account group "${group.name}"? This cannot be undone, and it will be refused if subgroups or accounts still use it.`, tone: 'danger', confirmLabel: 'Delete' }))) return;
    router.delete(`/account-groups/${group.id}`, {
        preserveScroll: true,
        onSuccess: () => toast({ message: 'Account group deleted', variant: 'success' }),
        onError: (errors) => toast({ message: errors.account_group ?? Object.values(errors)[0] ?? 'Could not delete the group.', variant: 'danger' }),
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
        cell: ({ row }) => row.original.account_head?.name ?? '-',
    },
    { accessorKey: 'name', header: 'Group Name' },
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
        <PageHeader title="Chart of Accounts" description="Top-level categories that organise your chart of accounts. Each group sits under an account head and can be split into subgroups.">
            <Button v-if="can('accounts.create')" variant="primary" tone="purple" @click="openCreate">
                <Plus class="size-4" />
                New group
            </Button>
        </PageHeader>

        <ChartOfAccountsTabs current="groups" />

        <Card variant="panel" class="bg-white">
            <div v-if="groups.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                <p class="text-sm font-semibold text-text-strong">No account groups yet</p>
                <p v-if="can('accounts.create')" class="text-xs text-text-muted">Create your first group and it will be listed here.</p>
                <Button v-if="can('accounts.create')" variant="primary" tone="purple" @click="openCreate">
                    <Plus class="size-4" />
                    New group
                </Button>
            </div>
            <DataTable v-else :columns="columns" :data="groups" :page-size="10" empty-message="No account groups" />
        </Card>

        <Modal :open="showModal" :title="editing ? 'Edit Account Group' : 'New Account Group'" @update:open="onModalOpenChange">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="account_head_id">Account head <span class="text-danger">*</span></Label>
                        <InfoTip text="The main statement section (Assets, Liabilities, Income, Expense, Equity) this group belongs to." />
                    </div>
                    <Select
                        id="account_head_id"
                        v-model="form.account_head_id"
                        :options="headOptions"
                        placeholder="Select account head"
                    />
                    <p v-if="form.errors.account_head_id" class="mt-1 text-sm text-danger">{{ form.errors.account_head_id }}</p>
                </div>

                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label for="name">Name <span class="text-danger">*</span></Label>
                        <InfoTip text="Account group is the broadest level; subgroups and individual accounts go beneath it." />
                    </div>
                    <Input id="name" v-model="form.name" type="text" placeholder="e.g. Current Assets" required />
                    <SimilarNameWarning
                        :name="form.processing ? '' : form.name"
                        :entries="nameEntries"
                        :exclude="editing && { type: 'Group', id: editing.id }"
                    />
                    <p v-if="form.errors.name" class="mt-1 text-sm text-danger">{{ form.errors.name }}</p>
                </div>
            </form>

            <template #footer>
                <Button variant="secondary" tone="neutral" @click="closeModal">Cancel</Button>
                <Button variant="primary" tone="purple" :disabled="form.processing" @click="submit">
                    {{ editing ? 'Save changes' : 'Create group' }}
                </Button>
            </template>
        </Modal>
    </div>
</template>
