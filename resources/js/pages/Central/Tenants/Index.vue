<script setup>
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, CirclePause, CirclePlay, Ellipsis, Eye, LogIn, Plus, Search, X } from '@lucide/vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import DataTable from '@/components/ui/DataTable.vue';
import RowActions from '@/components/ui/RowActions.vue';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Label from '@/components/ui/Label.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';

defineOptions({ layout: AppLayout });

const props = defineProps({
    // Which list this is: 'active' (active + provisioning) or 'inactive' (suspended).
    list: { type: String, default: 'active' },
    tenants: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }),
    },
    filters: {
        type: Object,
        default: () => ({ search: null, status: null, subscription: null }),
    },
    statusOptions: { type: Array, default: () => [] },
    subscriptionOptions: { type: Array, default: () => [] },
});

const page = usePage();
const { toast } = useToast();
const { confirm } = useConfirm();

const isInactiveList = computed(() => props.list === 'inactive');

const listText = computed(() =>
    isInactiveList.value
        ? {
              title: 'Inactive tenants',
              description: 'Suspended companies. Their users cannot sign in, but all of their data is kept. Resume a tenant to restore access.',
              emptyTitle: 'No inactive tenants',
              emptyHint: 'A tenant you suspend is listed here.',
          }
        : {
              title: 'Active tenants',
              description: 'Every company in use or still being set up: open details, sign in as its admin, or suspend access.',
              emptyTitle: 'No active tenants',
              emptyHint: 'Create a tenant to get started.',
          },
);

useLayoutChrome(() => listText.value.title);

onMounted(() => {
    if (page.props.flash?.status) {
        toast({ message: page.props.flash.status, variant: 'success' });
    }
});

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? null);
const subscription = ref(props.filters.subscription ?? null);
const searching = ref(false);

const hasFilters = computed(() => Boolean(props.filters.search || props.filters.status || props.filters.subscription));

function applyFilters() {
    router.get(
        window.location.pathname,
        { search: search.value || undefined, status: status.value || undefined, subscription: subscription.value || undefined },
        { preserveState: true, preserveScroll: true, onStart: () => (searching.value = true), onFinish: () => (searching.value = false) },
    );
}

watch([status, subscription], ([statusValue, subscriptionValue]) => {
    if ((statusValue || null) !== (props.filters.status || null) || (subscriptionValue || null) !== (props.filters.subscription || null)) {
        applyFilters();
    }
});

function clearFilters() {
    search.value = '';
    status.value = null;
    subscription.value = null;
    router.get(
        window.location.pathname,
        {},
        { preserveState: true, preserveScroll: true, onStart: () => (searching.value = true), onFinish: () => (searching.value = false) },
    );
}

// Keyed by tenant id -> the action currently in flight for that row ('suspend'
// | 'resume' | 'impersonate' | null), so only the button that was actually
// clicked shows a spinner, not every row's button at once.
const rowAction = reactive({});

function isRowActionLoading(tenantId, action) {
    return rowAction[tenantId] === action;
}

function runRowAction(tenant, action, url) {
    rowAction[tenant.id] = action;
    router.post(url, {}, { preserveScroll: true, onFinish: () => (rowAction[tenant.id] = null) });
}

async function suspendRow(tenant) {
    const confirmed = await confirm({
        message: `Suspend ${tenant.company_name}? Its users will be blocked from signing in until you resume the tenant. No data is deleted.`,
        tone: 'danger',
        confirmLabel: 'Suspend',
    });

    if (confirmed) {
        runRowAction(tenant, 'suspend', `/tenants/${tenant.id}/suspend`);
    }
}

function resumeRow(tenant) {
    runRowAction(tenant, 'resume', `/tenants/${tenant.id}/resume`);
}

async function impersonateRow(tenant) {
    const confirmed = await confirm({
        message: `Sign in to ${tenant.company_name} as its admin? You will act inside their account, and the session is recorded in the activity log.`,
        confirmLabel: 'Impersonate',
    });

    if (confirmed) {
        runRowAction(tenant, 'impersonate', `/tenants/${tenant.id}/impersonate`);
    }
}

const statusBadgeVariant = {
    active: 'success',
    provisioning: 'warning',
    suspended: 'danger',
};

const statusLabel = {
    active: 'Active',
    provisioning: 'Provisioning',
    suspended: 'Suspended',
};

// Nothing is shown for an active subscription: only grace and expiry need attention.
function subscriptionBadge({ state, days_left: daysLeft } = {}) {
    if (state === 'grace') {
        return { variant: 'warning', label: `In grace · ${daysLeft} ${daysLeft === 1 ? 'day' : 'days'} left` };
    }

    return state === 'expired' ? { variant: 'danger', label: 'Expired · read-only' } : null;
}

/**
 * The state-changing row actions shown under the "More" button. Which ones
 * apply depends on the tenant's status; an action in flight is disabled.
 */
function moreActionsFor(tenant) {
    if (tenant.status === 'active') {
        return [
            {
                label: 'Impersonate',
                title: 'Sign in as this tenant admin',
                icon: LogIn,
                loading: isRowActionLoading(tenant.id, 'impersonate'),
                run: () => impersonateRow(tenant),
            },
            {
                label: 'Suspend',
                title: 'Block this tenant from signing in',
                icon: CirclePause,
                class: 'text-danger',
                loading: isRowActionLoading(tenant.id, 'suspend'),
                run: () => suspendRow(tenant),
            },
        ];
    }

    if (tenant.status === 'suspended') {
        return [
            {
                label: 'Resume',
                title: 'Restore access for this tenant',
                icon: CirclePlay,
                class: 'text-success',
                loading: isRowActionLoading(tenant.id, 'resume'),
                run: () => resumeRow(tenant),
            },
        ];
    }

    return [];
}

const columns = [
    { accessorKey: 'company_name', header: 'Company' },
    { accessorKey: 'domain', header: 'Domain' },
    {
        accessorKey: 'status',
        header: 'Status',
        numeric: false,
        cell: ({ row }) => {
            const badge = subscriptionBadge(row.original.subscription);

            return h('div', { class: 'flex flex-wrap items-center gap-1.5' }, [
                h(Badge, { variant: statusBadgeVariant[row.original.status] ?? 'neutral', pill: true }, () => statusLabel[row.original.status] ?? row.original.status),
                badge ? h(Badge, { variant: badge.variant, pill: true }, () => badge.label) : null,
            ]);
        },
    },
    { accessorKey: 'created_at', header: 'Created' },
    {
        id: 'actions',
        header: 'Actions',
        numeric: false,
        cell: ({ row }) => {
            const tenant = row.original;

            const moreActions = moreActionsFor(tenant);

            const buttons = [
                h(Tooltip, { label: 'Open tenant details' }, () =>
                    h(
                        Link,
                        {
                            href: `/tenants/${tenant.id}`,
                            class: 'inline-flex items-center gap-1.5 bg-bg-subtle px-2.5 py-1.5 text-xs font-semibold text-text-base transition-colors duration-150 ease-out hover:bg-primary-tint hover:text-primary',
                            'aria-label': `View ${tenant.company_name}`,
                        },
                        () => [h(Eye, { class: 'size-[13px]', 'aria-hidden': 'true' }), 'View'],
                    ),
                ),
            ];

            if (moreActions.length > 0) {
                buttons.push(
                    h(
                        RowActions,
                        { canEdit: false, canDelete: false, moreLabel: `More actions for ${tenant.company_name}` },
                        {
                            more: () =>
                                moreActions.map((action) =>
                                    h(
                                        DropdownMenuItem,
                                        { key: action.label, class: action.class, title: action.title, disabled: action.loading, onSelect: action.run },
                                        () => [h(action.icon, { class: 'size-3.5', 'aria-hidden': 'true' }), action.label],
                                    ),
                                ),
                        },
                    ),
                );
            }

            return h('div', { class: 'flex items-center gap-2' }, buttons);
        },
    },
];
</script>

<template>
    <div>
        <PageHeader :title="listText.title" :description="listText.description">
            <Button :as="Link" href="/tenants/create" variant="primary" tone="purple">
                <Plus class="size-4" />
                New tenant
            </Button>
        </PageHeader>

        <Card variant="panel" class="bg-bg-surface p-0">
            <div class="flex flex-col gap-3 border-b border-border p-4 md:flex-row md:flex-wrap md:items-end">
                <div class="min-w-0 md:min-w-60 md:flex-1">
                    <Label for="tenant-search" class="mb-1.5">Search</Label>
                    <Input
                        id="tenant-search"
                        v-model="search"
                        type="search"
                        :icon="Search"
                        placeholder="Company name, domain, or email"
                        @keyup.enter="applyFilters"
                    />
                </div>
                <div v-if="!isInactiveList" class="md:w-52">
                    <Label class="mb-1.5">Status</Label>
                    <Select v-model="status" :options="statusOptions" placeholder="All statuses" />
                </div>
                <div class="md:w-52">
                    <Label class="mb-1.5">Subscription</Label>
                    <Select v-model="subscription" :options="subscriptionOptions" placeholder="All subscriptions" />
                </div>
                <div class="flex gap-2 [&>*]:flex-1 md:[&>*]:flex-none">
                    <Button variant="primary" tone="purple" :loading="searching" @click="applyFilters">
                        <Search class="size-4" />
                        Search
                    </Button>
                    <Button v-if="hasFilters" variant="secondary" tone="neutral" @click="clearFilters">
                        <X class="size-4" />
                        Clear
                    </Button>
                </div>
            </div>

            <div class="p-4">
                <div v-if="tenants.data.length === 0" class="flex flex-col items-center gap-3 py-10 text-center">
                    <p class="text-sm font-bold text-text-strong">
                        {{ hasFilters ? 'No tenants match your filters' : listText.emptyTitle }}
                    </p>
                    <p class="text-sm text-text-muted">
                        {{ hasFilters ? 'Try a different search or filter.' : listText.emptyHint }}
                    </p>
                    <Button v-if="hasFilters" variant="secondary" tone="purple" @click="clearFilters">
                        <X class="size-4" />
                        Clear filters
                    </Button>
                    <Button v-else-if="!isInactiveList" :as="Link" href="/tenants/create" variant="primary" tone="purple">
                        <Plus class="size-4" />
                        New tenant
                    </Button>
                </div>

                <template v-else>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <p class="text-xs text-text-muted" aria-live="polite">Showing {{ tenants.from }}–{{ tenants.to }} of {{ tenants.total }}</p>
                    </div>

                    <div class="hidden md:block">
                        <DataTable :columns="columns" :data="tenants.data" :page-size="Math.max(tenants.data.length, 1)" hide-pagination />
                    </div>

                    <!-- Phones: one card per tenant instead of a sideways-scrolling table. -->
                    <ul class="-mx-4 divide-y divide-border-soft border-t border-border-soft md:hidden">
                        <li v-for="tenant in tenants.data" :key="tenant.id" class="flex flex-col gap-2.5 px-4 py-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <Link :href="`/tenants/${tenant.id}`" class="text-sm font-bold break-words text-text-strong hover:text-primary">{{ tenant.company_name }}</Link>
                                    <p class="text-xs break-all text-text-muted">{{ tenant.domain }}</p>
                                </div>
                                <span class="shrink-0 text-xs text-text-faint tabular-nums">{{ tenant.created_at }}</span>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <Badge :variant="statusBadgeVariant[tenant.status] ?? 'neutral'" pill>{{ statusLabel[tenant.status] ?? tenant.status }}</Badge>
                                <Badge v-if="subscriptionBadge(tenant.subscription)" :variant="subscriptionBadge(tenant.subscription).variant" pill>
                                    {{ subscriptionBadge(tenant.subscription).label }}
                                </Badge>
                            </div>
                            <div class="flex gap-2 [&>*]:min-w-0 [&>*]:flex-1 [&>*]:px-2">
                                <Button :as="Link" :href="`/tenants/${tenant.id}`" variant="secondary" tone="neutral" :aria-label="`View ${tenant.company_name}`">
                                    <Eye class="hidden size-4 shrink-0 min-[400px]:block" aria-hidden="true" />
                                    View
                                </Button>
                                <DropdownMenu v-if="moreActionsFor(tenant).length > 0" align="end">
                                    <template #trigger>
                                        <Button
                                            variant="secondary"
                                            tone="neutral"
                                            :loading="Boolean(rowAction[tenant.id])"
                                            :aria-label="`More actions for ${tenant.company_name}`"
                                        >
                                            <Ellipsis class="hidden size-4 shrink-0 min-[400px]:block" aria-hidden="true" />
                                            More
                                        </Button>
                                    </template>
                                    <DropdownMenuItem
                                        v-for="action in moreActionsFor(tenant)"
                                        :key="action.label"
                                        :class="action.class"
                                        :title="action.title"
                                        :disabled="action.loading"
                                        @select="action.run"
                                    >
                                        <component :is="action.icon" class="size-3.5" aria-hidden="true" />
                                        {{ action.label }}
                                    </DropdownMenuItem>
                                </DropdownMenu>
                            </div>
                        </li>
                    </ul>

                    <nav class="mt-4 flex flex-col gap-3 border-t border-border-soft pt-4 sm:flex-row sm:items-center sm:justify-end" aria-label="Tenants pagination">
                        <div class="flex items-center justify-between gap-2 sm:justify-end">
                            <Button
                                v-if="tenants.prev_page_url"
                                :as="Link"
                                :href="tenants.prev_page_url"
                                preserve-state
                                preserve-scroll
                                variant="secondary"
                                tone="purple"
                                aria-label="Previous page"
                            >
                                <ChevronLeft class="size-4" aria-hidden="true" />
                                Previous
                            </Button>
                            <Button v-else variant="secondary" tone="purple" disabled aria-label="Previous page">
                                <ChevronLeft class="size-4" aria-hidden="true" />
                                Previous
                            </Button>
                            <span class="text-xs whitespace-nowrap text-text-muted">Page {{ tenants.current_page }} of {{ tenants.last_page }}</span>
                            <Button
                                v-if="tenants.next_page_url"
                                :as="Link"
                                :href="tenants.next_page_url"
                                preserve-state
                                preserve-scroll
                                variant="secondary"
                                tone="purple"
                                aria-label="Next page"
                            >
                                Next
                                <ChevronRight class="size-4" aria-hidden="true" />
                            </Button>
                            <Button v-else variant="secondary" tone="purple" disabled aria-label="Next page">
                                Next
                                <ChevronRight class="size-4" aria-hidden="true" />
                            </Button>
                        </div>
                    </nav>
                </template>
            </div>
        </Card>
    </div>
</template>
