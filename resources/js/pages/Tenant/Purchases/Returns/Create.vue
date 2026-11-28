<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney, formatQuantity, formatRate } from '@/lib/money';
import { todayInKathmandu } from '@/lib/format';
import { scrollToServerError } from '@/lib/purchaseReturnUnlinked';
import PurchaseReturnUnlinkedForm from '@/components/purchases/PurchaseReturnUnlinkedForm.vue';
import PurchaseReturnTotalsBar from '@/components/purchases/PurchaseReturnTotalsBar.vue';
import PurchaseSideProjectField from '@/components/purchases/PurchaseSideProjectField.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';
import { useConfirm } from '@/composables/useConfirm';
import { usePermissions } from '@/composables/usePermissions';

const props = defineProps({
    // A LengthAwarePaginator page of purchases, each line already carrying its
    // unit name and how much of it is still returnable. Loading every posted
    // purchase with all its lines stopped being viable long before a real shop
    // stops buying things.
    searchablePurchases: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0, prev_page_url: null, next_page_url: null }),
    },
    purchaseSearch: { type: String, default: null },
    refundAccounts: { type: Array, default: () => [] },
    bankAccounts: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    // Stockable items, each with its alternate units - the unlinked return
    // names an item directly instead of pointing at a purchase line.
    items: { type: Array, default: () => [] },
    defaultVatRate: { type: String, default: '13.00' },
    // Branch picker of the unlinked form only (BranchFormOptions::props()).
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
    // Active projects for the optional project picker.
    projects: { type: Array, default: () => [] },
});

const emit = defineEmits(['cancel', 'posted']);

const page = usePage();

const search = ref(props.purchaseSearch ?? '');
const searching = ref(false);

// The purchase list is filtered on the server, so a shop with ten thousand
// bills searches in the database rather than shipping them all to the browser.
function runSearch() {
    router.get(
        window.location.pathname,
        { purchase_search: search.value || undefined },
        {
            preserveState: true,
            preserveScroll: true,
            only: ['searchablePurchases', 'purchaseSearch'],
            onStart: () => (searching.value = true),
            onFinish: () => (searching.value = false),
        },
    );
}

function goToPage(url) {
    if (!url) return;

    router.get(url, {}, { preserveState: true, preserveScroll: true, only: ['searchablePurchases', 'purchaseSearch'] });
}

const purchaseOptions = computed(() =>
    props.searchablePurchases.data.map((purchase) => ({
        value: purchase.id,
        label: `#${purchase.id} - ${purchase.supplier?.name ?? '-'} (${formatMoney(purchase.total)})`,
        searchValue: `${purchase.id} ${purchase.supplier?.name ?? ''} ${purchase.bill_number ?? ''}`,
    })),
);

const refundAccountOptions = computed(() =>
    props.refundAccounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);

const form = useForm({
    purchase_id: null,
    // todayInKathmandu(), never new Date().toISOString(): before 05:45 Nepal
    // time the UTC day is still yesterday.
    date: todayInKathmandu(),
    reason: '',
    refund_account_id: null,
    store_id: null,
    // Defaults to the bill's project when a purchase is picked.
    project_id: null,
    lines: [],
});

const selectedPurchase = computed(
    () => props.searchablePurchases.data.find((purchase) => purchase.id === form.purchase_id) ?? null,
);

// A linked return is always filed in its purchase's branch (plan 12, section
// 5.4): no picker, the branch is shown read-only beside the purchase, and a
// multi-branch company is offered only that branch's stores. No branch_id is
// submitted; the server inherits it (DocumentBranch::inherited()).
const linkedStores = computed(() => {
    const branchId = selectedPurchase.value?.branch_id ?? null;

    if (page.props.branch?.isMulti !== true || branchId === null) {
        return props.stores;
    }

    return props.stores.filter((store) => store.branch_id === branchId);
});
const storeOptions = computed(() => linkedStores.value.map((s) => ({ value: s.id, label: s.name })));

watch(
    () => form.purchase_id,
    () => {
        const purchase = selectedPurchase.value;

        // A refusal belongs to the purchase it was posted against.
        form.clearErrors();
        submittedRows.value = [];

        // The return leaves the store the goods were received into unless the
        // user picks another one.
        form.store_id = purchase?.store_id ?? null;
        // The return nets against the bill inside the same project unless the
        // user picks another one.
        form.project_id = purchase?.project?.id ?? null;
        form.lines = purchase
            ? purchase.lines.map((line) => ({
                  purchase_line_id: line.id,
                  item_name: line.item_name ?? '-',
                  unit_name: line.unit_name ?? '',
                  quantity_purchased: line.quantity,
                  // Free goods received on that line (item 3). They are part
                  // of remaining_quantity, so they can go back too - the
                  // server credits the paid units first and the free ones at
                  // zero.
                  bonus_quantity: line.bonus_quantity ?? '0',
                  quantity_remaining: line.remaining_quantity,
                  rate: line.rate,
                  quantity: '',
              }))
            : [];
    },
);

// Active projects, plus the selected bill's own project when it is no longer
// active, so the defaulted value always has a label.
const linkedProjects = computed(() => {
    const billProject = selectedPurchase.value?.project ?? null;

    if (billProject === null || props.projects.some((project) => project.id === billProject.id)) {
        return props.projects;
    }

    return [...props.projects, billProject];
});

const isReturning = (line) => line.quantity !== '' && line.quantity !== '0';
const hasReturnableLine = computed(() => form.lines.some(isReturning));

// The payload drops blank-quantity rows, so the server's `lines.N.*` errors count
// the rows that were sent, not the rows on screen. Remember which rows each post
// carried so an error lands on its own row, not on whichever sits at index N.
const submittedRows = ref([]);

/**
 * Enter in a combobox text box with no highlighted option must not post the
 * return. Reka stops the event itself when it picks a highlighted option, so
 * only the leftover Enter reaches this handler.
 */
function blockComboboxEnterSubmit(event) {
    if (event.target?.getAttribute?.('role') === 'combobox') {
        event.preventDefault();
    }
}

function lineError(rowIndex, field) {
    const payloadIndex = submittedRows.value.indexOf(rowIndex);

    return payloadIndex === -1 ? null : (form.errors[`lines.${payloadIndex}.${field}`] ?? null);
}

// A failed post puts its banner at the top of a long form, out of sight.
const pageEl = ref(null);
const linesBannerEl = ref(null);

watch(
    () => form.processing,
    (processing) => {
        if (processing || mode.value !== 'linked' || Object.keys(form.errors).length === 0) {
            return;
        }

        // The `lines` banner when there is one, otherwise the first field error.
        nextTick(() => scrollToServerError(linesBannerEl.value, pageEl.value));
    },
);

/**
 * `linked` is a return against a bill this system posted; `unlinked` is goods
 * from opening stock, or bought before go-live, that have no Purchase row to
 * point at. The two post to different endpoints and share nothing but this
 * card; the unlinked form lives in PurchaseReturnUnlinkedForm.vue.
 *
 * Each mode has its own key (purchase_returns.create, and the stricter
 * unlinked_purchase_returns.create), so the switch only appears for a user
 * holding both and the form opens on whichever one the user may post.
 */
const { can } = usePermissions();
const canCreateLinked = computed(() => can('purchase_returns.create'));
const canCreateUnlinked = computed(() => can('unlinked_purchase_returns.create'));
const mode = ref(!canCreateLinked.value && canCreateUnlinked.value ? 'unlinked' : 'linked');

const canSubmit = computed(() => !form.processing && !!selectedPurchase.value && hasReturnableLine.value);
// First reason Save is off, in canSubmit's own order (read out beside the disabled button).
const blockedHint = computed(() => {
    if (!selectedPurchase.value) {
        return 'Select the original purchase to save.';
    }

    return hasReturnableLine.value ? undefined : 'Enter a quantity to return on at least one item to save.';
});
const returningCount = computed(() => form.lines.filter(isReturning).length);
const summary = computed(() =>
    selectedPurchase.value
        ? `${returningCount.value} of ${form.lines.length} item${form.lines.length === 1 ? '' : 's'} to return`
        : 'Select the original purchase to list its items.',
);

const { confirm } = useConfirm();
const unlinkedForm = ref(null);

/**
 * Move between the two forms. The unlinked form is destroyed by the switch, so
 * it asks first when it holds entries; the linked form asks when quantities
 * were entered, and discarding clears just those quantities. Switching with
 * nothing entered stays instant.
 */
async function switchMode(next) {
    if (next === mode.value) {
        return;
    }

    const hasEntries = mode.value === 'unlinked' ? unlinkedForm.value?.isDirty() === true : hasReturnableLine.value;

    if (hasEntries) {
        const discard = await confirm({
            title: 'Discard this purchase return?',
            message:
                mode.value === 'unlinked'
                    ? 'The items and details you entered have not been saved and will be lost if you switch.'
                    : 'The quantities you entered have not been saved and will be cleared if you switch.',
            tone: 'danger',
            confirmLabel: 'Discard return',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;

        if (mode.value === 'linked') {
            form.lines.forEach((line) => {
                line.quantity = '';
            });
            form.clearErrors();
        }
    }

    mode.value = next;
}

/** Cancel straight away when nothing was entered, otherwise ask before discarding. */
async function requestCancel() {
    // The unlinked form owns its own state, so it asks (or not) itself.
    if (mode.value === 'unlinked') {
        await unlinkedForm.value?.requestCancel();
        return;
    }

    if (form.isDirty) {
        const discard = await confirm({
            title: 'Discard this purchase return?',
            message: 'The items and details you entered have not been saved and will be lost.',
            tone: 'danger',
            confirmLabel: 'Discard return',
            cancelLabel: 'Keep editing',
        });
        if (!discard) return;
    }
    emit('cancel');
}

function submit() {
    submittedRows.value = form.lines.flatMap((line, rowIndex) => (isReturning(line) ? [rowIndex] : []));

    form.transform((data) => ({
        purchase_id: data.purchase_id,
        date: data.date,
        reason: data.reason || null,
        refund_account_id: data.refund_account_id || null,
        store_id: data.store_id || null,
        project_id: data.project_id || null,
        // Quantities go out as typed. Number() would round 0.00004 into a
        // charge with no stock behind it (audit P0-5).
        lines: data.lines
            .filter(isReturning)
            .map((line) => ({
                purchase_line_id: line.purchase_line_id,
                quantity: line.quantity,
            })),
    })).post('/purchase-returns', {
        preserveScroll: true,
        onSuccess: () => emit('posted'),
    });
}
</script>

<template>
    <div ref="pageEl" class="flex flex-1 flex-col">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="text-base font-bold text-text-strong">New purchase return</h3>
                <p class="text-xs text-text-muted">Send goods back to a supplier and issue a debit note. Stock reduces when you create the return. Fields marked * are required.</p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="requestCancel">Cancel</Button>
        </div>

        <div v-if="canCreateLinked && canCreateUnlinked" class="mb-4 flex flex-wrap items-center gap-2">
            <Button :variant="mode === 'linked' ? 'primary' : 'secondary'" tone="purple" type="button" @click="switchMode('linked')">
                Against a purchase
            </Button>
            <Button :variant="mode === 'unlinked' ? 'primary' : 'secondary'" tone="purple" type="button" @click="switchMode('unlinked')">
                Without a purchase
            </Button>
            <InfoTip text="Use &quot;Without a purchase&quot; for opening stock, or goods bought before this system went live." />
        </div>

        <p
            v-if="mode === 'linked' && form.errors.lines"
            ref="linesBannerEl"
            class="mb-4 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger"
            role="alert"
        >
            {{ form.errors.lines }}
        </p>

        <form v-if="mode === 'linked'" class="flex flex-1 flex-col gap-4" @keydown.enter="blockComboboxEnterSubmit" @submit.prevent="submit">
            <Card variant="panel" class="!p-4">
                <div class="mb-4 flex flex-wrap items-end gap-3">
                    <div class="min-w-[260px] flex-1">
                        <div class="mb-1 flex items-center gap-1">
                            <Label for="purchase-return-search">Find a purchase</Label>
                            <InfoTip text="Narrows the Original purchase list below. Press Enter or Search." />
                        </div>
                        <Input id="purchase-return-search" v-model="search" type="text" placeholder="Bill number, supplier or purchase id" @keydown.enter.prevent="runSearch" />
                    </div>
                    <Button variant="secondary" tone="purple" type="button" :loading="searching" @click="runSearch">
                        <Search class="size-4" />
                        Search
                    </Button>
                    <div class="flex items-center gap-2 text-xs text-text-muted">
                        <button
                            type="button"
                            class="border-[1.5px] border-border bg-white px-2 py-1 font-semibold disabled:opacity-40"
                            :disabled="!searchablePurchases.prev_page_url"
                            @click="goToPage(searchablePurchases.prev_page_url)"
                        >
                            Previous
                        </button>
                        <span>Page {{ searchablePurchases.current_page }} of {{ searchablePurchases.last_page }}</span>
                        <button
                            type="button"
                            class="border-[1.5px] border-border bg-white px-2 py-1 font-semibold disabled:opacity-40"
                            :disabled="!searchablePurchases.next_page_url"
                            @click="goToPage(searchablePurchases.next_page_url)"
                        >
                            Next
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <Label for="purchase-return-purchase" class="mb-1">Original purchase <span class="text-danger" aria-hidden="true">*</span></Label>
                        <Combobox
                            id="purchase-return-purchase"
                            :model-value="form.purchase_id"
                            :options="purchaseOptions"
                            placeholder="Select the original purchase"
                            :aria-describedby="form.errors.purchase_id ? 'purchase-return-purchase-error' : undefined"
                            @update:model-value="(v) => (form.purchase_id = v)"
                        />
                        <p v-if="form.errors.purchase_id" id="purchase-return-purchase-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.purchase_id }}</p>
                        <!-- The purchase's branch, which the return inherits (multi-branch only). -->
                        <div v-if="selectedPurchase && page.props.branch?.isMulti === true" class="mt-1">
                            <BranchBadge :branch-id="selectedPurchase.branch_id ?? null" />
                        </div>
                        <p v-if="form.errors.branch_id" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.branch_id }}</p>
                    </div>
                    <div>
                        <div class="mb-1 flex items-center gap-1">
                            <Label for="purchase-return-date">Return date (BS) <span class="text-danger" aria-hidden="true">*</span></Label>
                            <InfoTip text="Bikram Sambat date the goods went back to the supplier." />
                        </div>
                        <NepaliDateInput id="purchase-return-date" v-model="form.date" required :aria-describedby="form.errors.date ? 'purchase-return-date-error' : undefined" />
                        <p v-if="form.errors.date" id="purchase-return-date-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.date }}</p>
                    </div>
                    <div>
                        <Label for="purchase-return-reason" class="mb-1">Reason for return</Label>
                        <Input
                            id="purchase-return-reason"
                            v-model="form.reason"
                            type="text"
                            maxlength="255"
                            placeholder="e.g. Damaged goods (optional)"
                            :aria-describedby="form.errors.reason ? 'purchase-return-reason-error' : undefined"
                        />
                        <p v-if="form.errors.reason" id="purchase-return-reason-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.reason }}</p>
                    </div>
                    <div>
                        <div class="mb-1 flex items-center gap-1">
                            <Label for="purchase-return-refund">Refund via</Label>
                            <InfoTip text="Leave empty to only reduce what you owe the supplier." />
                        </div>
                        <Combobox
                            id="purchase-return-refund"
                            :model-value="form.refund_account_id"
                            :options="refundAccountOptions"
                            placeholder="No refund (debit note only)"
                            :aria-describedby="form.errors.refund_account_id ? 'purchase-return-refund-error' : undefined"
                            @update:model-value="(v) => (form.refund_account_id = v)"
                        />
                        <p v-if="form.errors.refund_account_id" id="purchase-return-refund-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.refund_account_id }}</p>
                    </div>
                    <div>
                        <Label for="purchase-return-store" class="mb-1">Store</Label>
                        <Combobox
                            id="purchase-return-store"
                            :model-value="form.store_id"
                            :options="storeOptions"
                            placeholder="The purchase's store"
                            :aria-describedby="form.errors.store_id ? 'purchase-return-store-error' : undefined"
                            @update:model-value="(v) => (form.store_id = v)"
                        />
                        <p v-if="form.errors.store_id" id="purchase-return-store-error" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.store_id }}</p>
                    </div>
                    <PurchaseSideProjectField
                        v-if="linkedProjects.length > 0"
                        id="purchase-return-project"
                        v-model="form.project_id"
                        :projects="linkedProjects"
                        :error="form.errors.project_id"
                    />
                </div>
            </Card>

            <Card variant="panel" class="!p-4">
                <template #title>
                    <div class="flex items-center gap-1">
                        <span>Items to return <span class="text-danger">*</span></span>
                        <InfoTip
                            text="Quantities are in the unit each line was purchased in. Returning one Box of twelve puts twelve pieces back out of stock. Free goods can be returned too: paid units are credited first, so anything beyond the billed quantity goes back at no value."
                        />
                    </div>
                </template>

                <p v-if="!selectedPurchase" class="py-6 text-center text-sm text-text-faint">
                    Select the original purchase above to list its items, then enter the quantity to return on each line.
                </p>

                <div v-else>
                    <div class="mb-3 flex items-center gap-1.5">
                        <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">On this purchase</span>
                        <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ form.lines.length }}</span>
                    </div>

                    <div class="-mx-1 overflow-x-auto px-1 pb-1">
                        <div class="min-w-[820px]">
                            <div class="mb-2 grid grid-cols-[1fr_90px_110px_110px_90px_110px_140px] gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">
                                <span>Item</span>
                                <span>Unit</span>
                                <span class="text-right">Rate (Rs.)</span>
                                <span class="text-right">Purchased qty</span>
                                <span class="text-right">Free qty</span>
                                <span class="text-right">Still returnable</span>
                                <span class="text-right">Quantity to return</span>
                            </div>

                        <div
                            v-for="(line, index) in form.lines"
                            :key="line.purchase_line_id"
                            class="mb-2 grid grid-cols-[1fr_90px_110px_110px_90px_110px_140px] items-start gap-2"
                        >
                            <span class="pt-2 text-sm text-text-strong">{{ line.item_name }}</span>
                            <span class="pt-2 text-xs text-text-muted">{{ line.unit_name || '-' }}</span>
                            <span class="pt-2 text-right text-sm text-text-muted">{{ formatRate(line.rate) }}</span>
                            <span class="pt-2 text-right text-sm text-text-muted">{{ formatQuantity(line.quantity_purchased) }}</span>
                            <span class="pt-2 text-right text-sm text-text-muted">{{ formatQuantity(line.bonus_quantity) }}</span>
                            <span class="pt-2 text-right text-sm text-text-muted">{{ formatQuantity(line.quantity_remaining) }}</span>
                            <div>
                                <Input
                                    v-model="form.lines[index].quantity"
                                    class="text-right"
                                    type="number"
                                    min="0"
                                    step="0.0001"
                                    :max="line.quantity_remaining"
                                    placeholder="0"
                                    :aria-label="`Quantity to return for ${line.item_name}`"
                                    :aria-describedby="lineError(index, 'quantity') ? `purchase-return-line-error-${index}` : undefined"
                                />
                                <p v-if="lineError(index, 'quantity')" :id="`purchase-return-line-error-${index}`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ lineError(index, 'quantity') }}
                                </p>
                            </div>
                        </div>
                        </div>
                    </div>
                </div>
            </Card>

            <PurchaseReturnTotalsBar
                :summary="summary"
                :can-submit="canSubmit"
                :blocked-hint="blockedHint"
                :processing="form.processing"
                @cancel="requestCancel"
            />
        </form>

        <PurchaseReturnUnlinkedForm
            v-else
            ref="unlinkedForm"
            :suppliers="suppliers"
            :stores="stores"
            :bank-accounts="bankAccounts"
            :items="items"
            :default-vat-rate="defaultVatRate"
            :branch-options="branchOptions"
            :default-branch-id="defaultBranchId"
            :projects="projects"
            @cancel="emit('cancel')"
            @posted="emit('posted')"
        />
    </div>
</template>
