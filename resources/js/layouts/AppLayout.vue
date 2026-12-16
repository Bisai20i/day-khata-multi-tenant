<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ChevronDown, FileSignature, FileText, Menu, Package, PackageSearch, Plus, ScanBarcode, Search, ShoppingCart, Users, X } from '@lucide/vue';
import { PopoverAnchor, PopoverContent, PopoverPortal, PopoverRoot } from 'reka-ui';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import Toaster from '@/components/ui/Toaster.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import SidebarNav from '@/components/layout/SidebarNav.vue';
import BranchSwitcher from '@/components/layout/BranchSwitcher.vue';
import logoMark from '@/assets/brand/logo-mark.png';
import { navGroups, centralNavItems } from '@/lib/nav-items';
import { filterNavByPermission } from '@/lib/filterNavByPermission';
import { reportCategories } from '@/lib/report-catalog';
import { createPermissionChecker } from '@/lib/permissions';
import { formatBsDate } from '@/lib/format';
import { QUICK_CREATE_ACTIONS, POS_PERMISSIONS, allowedActions, holdsAll } from '@/lib/quickActions';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import { useOpenFiscalYear } from '@/composables/useOpenFiscalYear';
import { useToast } from '@/composables/useToast';
import { useLiveDataRefresh } from '@/composables/useLiveDataRefresh';

const page = usePage();
useLiveDataRefresh();

// No open fiscal year means nothing can be posted: a banner explains why the
// create buttons are gone, and a posting request that slips through (e.g.
// from a tab opened earlier) comes back with a `fiscal_year` error that no
// form field owns, so it is surfaced as a toast here instead. The report and
// ledger pages send `from` / `to` through GET filters with no form to show a
// field error, so a rejected date range ("2025-07-16 00:00:00", to before
// from) is surfaced the same way instead of silently doing nothing.
const { fiscalYearIsOpen, isReadOnly, subscription } = useOpenFiscalYear();
// A read-only company cannot set up a fiscal year either, so only the
// subscription banner shows then.
const showFiscalYearBanner = computed(() => !fiscalYearIsOpen.value && !isReadOnly.value && !page.url.startsWith('/fiscal-years'));
const { toast } = useToast();

// Grace / expired banner, for tenant users only: central tenant pages receive a
// `tenant` prop too, but that is the record being viewed.
const subscriptionNotice = computed(() => {
    if (!page.props.auth?.user || !subscription.value) return null;

    const { state, kind, grace_ends_on: graceEndsOn, days_left: daysLeft, support_email: supportEmail } = subscription.value;

    return {
        expired: state === 'expired',
        ended: kind === 'license' ? 'Your license has ended.' : 'Your free trial has ended.',
        daysLeft: daysLeft === 1 ? '1 day' : `${daysLeft} days`,
        until: formatBsDate(graceEndsOn) ? `${formatBsDate(graceEndsOn)} BS` : graceEndsOn,
        supportEmail,
    };
});

watch(
    () => page.props.errors?.fiscal_year ?? page.props.errors?.from ?? page.props.errors?.to,
    (message) => {
        if (message) {
            toast({ message, variant: 'danger' });
        }
    },
);

// title comes from useLayoutChrome (set by whichever page is currently
// mounted inside our slot); fullscreen hides the sidebar/navbar entirely,
// used by Pos.vue's focus-mode toggle to get close to the legacy POS's
// distraction-free, full-page app shell without a separate layout.
const chrome = useLayoutChrome();

// Central pages authenticate as a platform admin, tenant pages as a tenant
// user - whichever the current guard resolved decides which nav list this
// visit gets. Previously each of the ~80 pages built + passed this down as
// a `nav-items` prop; now AppLayout (persistent across navigations, see
// useLayoutChrome's docblock) derives it itself from the shared page props.
const navItems = computed(() => {
    if (page.props.auth?.platformAdmin) return centralNavItems;
    if (page.props.auth?.user) {
        // Tenant nav only: hide items the user's permissions do not grant.
        const { can } = createPermissionChecker(page.props.auth.can, page.props.auth.isOwner);
        return filterNavByPermission(navGroups(), can);
    }
    return [];
});

/**
 * Either context's authenticated principal: a central platform admin or a
 * tenant user, whichever the current guard resolved. Both are shared as
 * `auth.platformAdmin` / `auth.user` by HandleInertiaRequests.
 */
const currentPrincipal = computed(() => page.props.auth?.platformAdmin ?? page.props.auth?.user ?? null);

// Tenant pages pass grouped navItems ([{ label, items }] and/or
// [{ label, categories: [{ label, items }] }]); Central pages still pass a
// flat legacy list ([{ label, href, icon }]). Normalize into sections here so
// the template only ever renders one shape: every section has either `items`
// (flat leaf pages) or `categories` (a collapsible middle tier), never both.
const sections = computed(() => {
    if (navItems.value.length > 0 && (Array.isArray(navItems.value[0]?.items) || Array.isArray(navItems.value[0]?.categories))) {
        return navItems.value;
    }
    return [{ label: null, items: navItems.value }];
});

const isPlatformAdmin = computed(() => Boolean(page.props.auth?.platformAdmin));

const canManageSettings = computed(() => {
    if (!page.props.auth?.user) return false;
    if (page.props.auth.isOwner) return true;
    return Boolean(page.props.auth?.can?.['settings.manage']);
});

function toTitleCase(text) {
    return text.toLowerCase().replace(/\b\w/g, (character) => character.toUpperCase());
}

const searchInput = ref(null);

/**
 * Below `lg` the sidebar is an off-canvas drawer toggled from the header;
 * from `lg` up it is always shown and this flag is ignored. Any navigation
 * closes it so the new page is not left hidden behind the drawer.
 */
const sidebarOpen = ref(false);

watch(
    () => page.url,
    () => {
        sidebarOpen.value = false;
    },
);

function onGlobalKeydown(event) {
    if (event.key === 'Escape' && sidebarOpen.value) {
        sidebarOpen.value = false;
        return;
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' && page.props.auth?.user) {
        event.preventDefault();
        searchInput.value?.focus();
        searchInput.value?.select();
    }
}

onMounted(() => window.addEventListener('keydown', onGlobalKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onGlobalKeydown));

function logout() {
    router.post('/logout');
}

/**
 * Navbar quick-search (tenant app only, see the `v-if="page.props.auth?.user"`
 * gate around it in the template - central platform-admin has no equivalent
 * searchable domain data). This is a client-side command palette: it jumps
 * to pages/actions rather than searching customer/item records, so matching
 * happens in-memory against a static command list - no backend round trip.
 */
const ReportIcon = FileText;
const QUICK_ACTION_ICONS = { sale: ShoppingCart, purchase: PackageSearch, quotation: FileSignature, customer: Users, item: Package };

const layoutPermissions = computed(() => createPermissionChecker(page.props.auth?.can, page.props.auth?.isOwner));

// The one permission-filtered create list (lib/quickActions) feeds both the
// palette's "Quick Actions" group and the header "+" menu, so a user never
// sees a shortcut to a create screen their role would 403 on.
const quickActions = computed(() =>
    allowedActions(QUICK_CREATE_ACTIONS, layoutPermissions.value.can).map((action) => ({
        label: action.label,
        href: action.href,
        icon: QUICK_ACTION_ICONS[action.icon],
        group: 'Quick Actions',
    })),
);

const canOpenPos = computed(() => holdsAll(POS_PERMISSIONS, layoutPermissions.value.can));

// Every sidebar destination, flattened out of `sections` (already normalized
// and permission-filtered) into the same { label, href, icon, group } shape as
// the quick actions above. Each command's `group` is its category label when
// the section has categories, falling back to the section label for flat
// sections. Every report in the catalog is added too (the sidebar only links
// a few), filtered by the same permissions and de-duplicated by href.
const navCommands = computed(() => {
    const commands = sections.value.flatMap((section) =>
        (section.categories ?? [{ label: section.label, items: section.items }]).flatMap((category) =>
            category.items.map((item) => ({
                label: item.label,
                href: item.href,
                icon: item.icon,
                group: category.label ? (section.categories ? category.label : toTitleCase(category.label)) : 'Navigate',
            })),
        ),
    );

    if (!page.props.auth?.user || isPlatformAdmin.value) return commands;

    const known = new Set(commands.map((command) => command.href));
    const reports = filterNavByPermission(reportCategories({ branchLabel: page.props.branchLabel || 'Branch', isMultiBranch: page.props.branch?.isMulti === true }), layoutPermissions.value.can)
        .flatMap((category) => category.items)
        .filter((item) => !known.has(item.href))
        .map((item) => ({ label: item.label, href: item.href, icon: ReportIcon, group: 'Reports' }));

    return [...commands, ...reports];
});

const allCommands = computed(() => [...quickActions.value, ...navCommands.value]);

const searchQuery = ref('');
const searchOpen = ref(false);
const activeIndex = ref(0);

// Flat, in-order matches - used both for keyboard-navigation indices and as
// the source for the grouped view below.
const filteredCommands = computed(() => {
    const query = searchQuery.value.trim().toLowerCase();
    if (query === '') return [];
    return allCommands.value.filter(
        (command) => command.label.toLowerCase().includes(query) || command.group.toLowerCase().includes(query),
    );
});

// Same matches grouped by their nav group / "Quick Actions", each entry
// keeping its index into `filteredCommands` so the template can highlight
// the active (keyboard-selected) row without losing the grouping.
const groupedResults = computed(() => {
    const byGroup = new Map();
    filteredCommands.value.forEach((command, index) => {
        if (!byGroup.has(command.group)) byGroup.set(command.group, []);
        byGroup.get(command.group).push({ ...command, index });
    });
    return [...byGroup.entries()].map(([label, items]) => ({ label, items }));
});

function onSearchInput() {
    activeIndex.value = 0;
    searchOpen.value = searchQuery.value.trim() !== '';
}

function moveActiveIndex(delta) {
    const total = filteredCommands.value.length;
    if (total === 0) return;
    activeIndex.value = (activeIndex.value + delta + total) % total;
}

function selectCommand(command) {
    searchOpen.value = false;
    searchQuery.value = '';
    router.visit(command.href);
}

function selectActiveCommand() {
    if (!filteredCommands.value.length || activeIndex.value < 0 || activeIndex.value >= filteredCommands.value.length) {
        return;
    }
    const command = filteredCommands.value[activeIndex.value];
    if (command) selectCommand(command);
}
</script>

<template>
    <Head :title="chrome.title" />

    <div class="flex h-dvh overflow-hidden bg-bg-page">
        <div
            v-if="!chrome.fullscreen && sidebarOpen"
            class="fixed inset-0 z-30 bg-overlay lg:hidden"
            aria-hidden="true"
            @click="sidebarOpen = false"
        ></div>

        <aside
            v-if="!chrome.fullscreen"
            id="app-sidebar"
            class="fixed inset-y-0 left-0 z-40 flex w-[264px] shrink-0 flex-col border-r border-border bg-bg-surface transition-[transform,visibility] duration-200 ease-out lg:static lg:visible lg:translate-x-0 lg:transition-none motion-reduce:transition-none"
            :class="sidebarOpen ? 'visible translate-x-0 shadow-[0_8px_24px_rgba(0,0,0,.12)] lg:shadow-none' : 'invisible -translate-x-full'"
        >
            <div class="flex h-16 shrink-0 items-center gap-2.5 border-b border-border px-5">
                <img :src="logoMark" alt="Day Khata" class="size-[30px] shrink-0 object-contain" />
                <div class="min-w-0 leading-tight">
                    <p class="text-sm font-bold text-text-strong">Day Khata</p>
                    <!-- Central pages such as the tenant detail page also receive a
                         `tenant` prop; that is the record being viewed, not the
                         workspace, so platform admins always see "Platform Admin". -->
                    <p
                        v-if="!isPlatformAdmin && page.props.tenant?.company_name"
                        class="truncate text-[10px] font-bold tracking-wide text-text-faint uppercase"
                    >
                        {{ page.props.tenant.company_name }}
                    </p>
                    <p v-else-if="isPlatformAdmin" class="text-[10px] font-bold tracking-wide text-text-faint uppercase">Platform Admin</p>
                </div>
                <button
                    type="button"
                    class="ml-auto flex size-9 cursor-pointer items-center justify-center text-text-muted hover:bg-bg-subtle hover:text-text-strong focus-visible:outline-2 focus-visible:outline-primary lg:hidden"
                    aria-label="Close menu"
                    @click="sidebarOpen = false"
                >
                    <X class="size-5" />
                </button>
            </div>

            <SidebarNav :sections="sections" :accordion="!isPlatformAdmin" />

            <div class="flex shrink-0 items-center gap-2.5 border-t border-border px-3.5 py-3">
                <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-tint text-sm font-bold text-primary">
                    {{ currentPrincipal?.name?.charAt(0)?.toUpperCase() }}
                </div>
                <div class="min-w-0 leading-tight">
                    <p class="overflow-hidden text-ellipsis whitespace-nowrap text-sm font-semibold text-text-strong">
                        {{ currentPrincipal?.name }}
                    </p>
                    <p class="overflow-hidden text-ellipsis whitespace-nowrap text-xs text-text-muted">
                        {{ currentPrincipal?.email }}
                    </p>
                    <p v-if="isPlatformAdmin" class="text-[10px] font-bold tracking-wide text-primary uppercase">Platform Admin</p>
                </div>
            </div>
        </aside>

        <div class="flex min-h-0 min-w-0 flex-1 flex-col">
            <header v-if="!chrome.fullscreen" class="flex h-16 shrink-0 items-center justify-between gap-3 border-b border-border bg-bg-surface px-4 sm:px-6">
                <div class="flex min-w-0 items-center gap-2">
                    <button
                        type="button"
                        class="-ml-2 flex size-10 shrink-0 cursor-pointer items-center justify-center text-text-muted hover:bg-bg-subtle hover:text-text-strong focus-visible:outline-2 focus-visible:outline-primary lg:hidden"
                        aria-label="Open menu"
                        aria-controls="app-sidebar"
                        :aria-expanded="sidebarOpen"
                        @click="sidebarOpen = true"
                    >
                        <Menu class="size-5" />
                    </button>
                    <h1 class="min-w-0 truncate text-sm font-bold text-text-strong">
                        {{ chrome.title }}
                    </h1>
                </div>

                <div v-if="page.props.auth?.user" class="mx-auto hidden max-w-[340px] flex-1 items-center md:flex">
                    <PopoverRoot v-model:open="searchOpen">
                        <PopoverAnchor as-child>
                            <div class="relative w-full">
                                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-faint" />
                                <input
                                    ref="searchInput"
                                    v-model="searchQuery"
                                    type="text"
                                    role="combobox"
                                    aria-label="Search pages and actions"
                                    aria-autocomplete="list"
                                    aria-controls="command-results"
                                    :aria-expanded="searchOpen"
                                    :aria-activedescendant="searchOpen && filteredCommands.length ? `command-option-${activeIndex}` : undefined"
                                    placeholder="Navigate pages and actions (Ctrl K)"
                                    class="w-full border border-border bg-bg-subtle py-1.5 pr-3 pl-8 text-[12.5px] text-text-base placeholder:text-text-faint focus:border-primary focus:bg-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                                    @input="onSearchInput"
                                    @focus="() => { if (searchQuery.trim() !== '') searchOpen = true; }"
                                    @keydown.esc="searchOpen = false"
                                    @keydown.down.prevent="moveActiveIndex(1)"
                                    @keydown.up.prevent="moveActiveIndex(-1)"
                                    @keydown.enter.prevent="selectActiveCommand"
                                />
                            </div>
                        </PopoverAnchor>

                        <PopoverPortal>
                            <PopoverContent
                                class="z-50 w-[var(--reka-popover-trigger-width)] border-[1.5px] border-border bg-white shadow-[0_8px_24px_rgba(0,0,0,.12)]"
                                position="popper"
                                side="bottom"
                                align="start"
                                :side-offset="4"
                                @open-auto-focus.prevent
                            >
                                <div id="command-results" role="listbox" class="max-h-80 overflow-y-auto p-1">
                                    <p v-if="filteredCommands.length === 0" class="px-2.5 py-3 text-center text-[12.5px] text-text-faint">
                                        No results for "{{ searchQuery.trim() }}"
                                    </p>
                                    <template v-else>
                                        <div v-for="group in groupedResults" :key="group.label" class="flex flex-col">
                                            <p class="px-2.5 pt-2 pb-1 text-[10px] font-bold tracking-wide text-text-faint uppercase">{{ group.label }}</p>
                                            <button
                                                v-for="command in group.items"
                                                :key="`${command.group}-${command.href}-${command.label}`"
                                                :id="`command-option-${command.index}`"
                                                type="button"
                                                role="option"
                                                :aria-selected="command.index === activeIndex"
                                                class="flex w-full items-center gap-2.5 px-2.5 py-2 text-left text-[13px] outline-none"
                                                :class="
                                                    command.index === activeIndex
                                                        ? 'bg-primary-tint text-primary'
                                                        : 'hover:bg-primary-tint hover:text-primary'
                                                "
                                                @mouseenter="activeIndex = command.index"
                                                @click="selectCommand(command)"
                                            >
                                                <component :is="command.icon" v-if="command.icon" class="size-3.5 shrink-0 text-text-faint" />
                                                <span class="min-w-0 flex-1 truncate font-medium text-text-base">{{ command.label }}</span>
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </PopoverContent>
                        </PopoverPortal>
                    </PopoverRoot>
                </div>
                <div v-else class="mx-auto hidden max-w-[340px] flex-1 items-center md:flex"></div>

                <div class="flex shrink-0 items-center gap-3 sm:gap-4">
                    <BranchSwitcher v-if="page.props.auth?.user" />

                    <DropdownMenu v-if="page.props.auth?.user && quickActions.length > 0" align="end">
                        <template #trigger>
                            <button type="button" title="Quick Create" aria-label="Quick Create" class="flex cursor-pointer items-center justify-center text-text-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
                                <Plus class="size-5" />
                            </button>
                        </template>

                        <DropdownMenuItem v-for="action in quickActions" :key="action.href" @select="() => router.visit(action.href)">
                            <component :is="action.icon" class="mr-2 size-4 shrink-0 text-text-faint" />{{ action.label }}
                        </DropdownMenuItem>
                    </DropdownMenu>

                    <Tooltip v-if="page.props.auth?.user && canOpenPos" label="POS">
                        <Link href="/pos" aria-label="POS" class="flex cursor-pointer items-center justify-center text-text-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
                            <ScanBarcode class="size-5" />
                        </Link>
                    </Tooltip>

                    <!-- Notifications bell intentionally omitted until a notifications feature exists. -->

                    <div class="hidden h-[22px] w-px bg-border sm:block"></div>

                    <DropdownMenu align="end">
                        <template #trigger>
                            <button type="button" aria-label="Account menu" class="flex cursor-pointer items-center gap-2.5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-tint text-sm font-bold text-primary">
                                    {{ currentPrincipal?.name?.charAt(0)?.toUpperCase() }}
                                </div>
                                <span class="hidden text-left leading-tight sm:block">
                                    <span class="block text-sm font-semibold text-text-strong">{{ currentPrincipal?.name }}</span>
                                    <span v-if="isPlatformAdmin" class="block text-[10px] font-bold tracking-wide text-text-faint uppercase">Platform Admin</span>
                                </span>
                                <ChevronDown class="hidden size-4 text-text-muted sm:block" />
                            </button>
                        </template>

                        <DropdownMenuItem v-if="page.props.auth?.user" @select="() => router.visit('/profile')">
                            My Profile
                        </DropdownMenuItem>
                        <DropdownMenuItem v-if="canManageSettings" @select="() => router.visit('/settings')">
                            Company Setup
                        </DropdownMenuItem>
                        <DropdownMenuItem v-if="page.props.auth?.platformAdmin" @select="() => router.visit('/two-factor')">
                            Security (two-factor)
                        </DropdownMenuItem>
                        <DropdownMenuItem @select="logout">Log out</DropdownMenuItem>
                    </DropdownMenu>
                </div>
            </header>

            <!-- Unpadded pages (POS) fill the viewport: as a flex column they
                 give a banner its height instead of being pushed below the fold. -->
            <main :class="['min-h-0 flex-1 overflow-y-auto bg-bg-page', !chrome.padded ? 'flex flex-col p-0' : chrome.fullscreen ? 'p-4' : 'p-4 sm:p-6']">
                <div
                    v-if="subscriptionNotice"
                    class="mb-4 border-[1.5px] border-warning-text bg-warning-bg px-3 py-3 text-sm text-warning-text"
                    role="alert"
                >
                    <p>
                        <span class="font-semibold">{{ subscriptionNotice.ended }}</span>
                        <template v-if="subscriptionNotice.expired">
                            This account is read-only: you can view, print and export, but not create or change anything.
                        </template>
                        <template v-else>
                            You have {{ subscriptionNotice.daysLeft }} left (until {{ subscriptionNotice.until }}) before this account becomes read-only.
                        </template>
                        <template v-if="subscriptionNotice.supportEmail">
                            Contact
                            <a :href="`mailto:${subscriptionNotice.supportEmail}`" class="font-semibold underline hover:no-underline focus-visible:outline-2 focus-visible:outline-primary">{{ subscriptionNotice.supportEmail }}</a>
                            to renew.
                        </template>
                        <template v-else>Contact support to renew.</template>
                    </p>
                </div>
                <div
                    v-if="showFiscalYearBanner"
                    class="mb-4 flex flex-wrap items-center justify-between gap-3 border-[1.5px] border-warning-text bg-warning-bg px-3 py-3 text-sm text-warning-text"
                    role="alert"
                >
                    <p><span class="font-semibold">No open fiscal year.</span> Set up a fiscal year before you can post sales, purchases or other entries.</p>
                    <Link href="/fiscal-years" class="font-semibold underline hover:no-underline focus-visible:outline-2 focus-visible:outline-primary">Set up fiscal year</Link>
                </div>
                <!-- Central pages are read-and-form screens, not wide data grids, so
                     they get a centred max width instead of stretching edge to edge
                     on large monitors. Tenant pages (POS, ledgers) keep full width. -->
                <div v-if="isPlatformAdmin" class="mx-auto flex min-h-full w-full max-w-7xl flex-col">
                    <slot />
                </div>
                <slot v-else />
            </main>
        </div>
    </div>

    <Toaster />
    <ConfirmDialog />
</template>
