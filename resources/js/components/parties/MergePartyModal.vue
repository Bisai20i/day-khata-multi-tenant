<script setup>
import { computed, ref, watch } from 'vue';
import { Search, X } from '@lucide/vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';
import { usePartyMerge } from '@/composables/usePartyMerge';
import { formatMoney } from '@/lib/money';

/**
 * Merge a customer and a supplier that are the same real party into one
 * (one ledger, still both a customer and a supplier). Opened from a customer
 * or supplier row: `type` says which side that was and `party` is preselected
 * there; the other side is found with a debounced search. Nothing is written
 * until the user has seen the preview, picked which ledger to keep and ticked
 * the confirmation. Emits `close` after a successful merge or on dismissal.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    type: { type: String, default: 'customer' },
    party: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const SIDES = [
    { type: 'customer', label: 'Customer', keepLabel: 'The customer (ledger stays under Sundry Debtors)' },
    { type: 'supplier', label: 'Supplier', keepLabel: 'The supplier (ledger stays under Sundry Creditors)' },
];

const DOCUMENT_LABELS = {
    sales: 'Sales',
    sale_returns: 'Sales returns',
    quotations: 'Quotations',
    receipts: 'Receipts',
    purchases: 'Purchases',
    purchase_returns: 'Purchase returns',
    payments: 'Payments',
    capital_sales: 'Capital sales',
    capital_purchases: 'Capital purchases',
};

const { results, searching, preview, previewLoading, previewError, processing, errors, searchCandidates, clearResults, clearPreview, loadPreview, submit, reset } =
    usePartyMerge();

const selected = ref({ customer: null, supplier: null });
const query = ref({ customer: '', supplier: '' });
const keep = ref('customer');
const confirmed = ref(false);

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) return;

        reset();
        selected.value = { customer: null, supplier: null };
        query.value = { customer: '', supplier: '' };
        selected.value[props.type] = props.party ? { id: props.party.id, name: props.party.name, mobile_no: props.party.mobile_no ?? null } : null;
        keep.value = props.type === 'supplier' ? 'supplier' : 'customer';
        confirmed.value = false;
    },
    { immediate: true },
);

// Any change of the pair invalidates the preview and the confirmation.
watch(
    () => [selected.value.customer?.id, selected.value.supplier?.id],
    ([customerId, supplierId]) => {
        confirmed.value = false;
        errors.value = {};

        if (customerId && supplierId) {
            loadPreview(customerId, supplierId);
        } else {
            clearPreview();
        }
    },
);

function onQuery(type, value) {
    query.value[type] = value;
    searchCandidates(type, value);
}

function pick(type, row) {
    if (row.is_combined) return;

    selected.value[type] = { id: row.id, name: row.name, mobile_no: row.mobile_no ?? null };
    query.value[type] = '';
    clearResults(type);
}

function clearSide(type) {
    selected.value[type] = null;
}

function describeNet(side, netAbs) {
    if (side === 'receivable') return `${formatMoney(netAbs)} Receivable`;
    if (side === 'payable') return `${formatMoney(netAbs)} Payable`;

    return 'Settled';
}

function documentLines(counts) {
    return Object.entries(counts ?? {})
        .filter(([, count]) => count > 0)
        .map(([key, count]) => `${DOCUMENT_LABELS[key] ?? key.replace(/_/g, ' ')}: ${count}`);
}

const cards = computed(() =>
    preview.value
        ? SIDES.map((side) => ({ ...side, data: preview.value[side.type] })).filter((card) => card.data)
        : [],
);

// `blockers` apply whichever record is kept; `blockers_by_keep[side]` is the
// full list for keeping that side (a superset). An older response without
// `blockers_by_keep` falls back to `blockers`.
const hardBlockers = computed(() => preview.value?.blockers ?? []);
const blockersFor = (side) => preview.value?.blockers_by_keep?.[side] ?? hardBlockers.value;
const blockers = computed(() => blockersFor(keep.value));
const warnings = computed(() => preview.value?.warnings ?? []);

// The keep choice is only offered when nothing blocks both choices.
const showKeepChoice = computed(() => !!preview.value && hardBlockers.value.length === 0);

// One flat list of messages out of an error bag value (string, array of strings or nested).
function flattenMessages(value) {
    if (Array.isArray(value)) return value.flatMap(flattenMessages);

    return value ? [String(value)] : [];
}

// Server errors. Every key of the bag is listed - the known ones (`merge`,
// `customer_id`, `supplier_id`, `keep`, `confirm`) and any key the server adds
// later - except `keep` while it shows inline under the radios.
const errorMessages = computed(() => {
    const messages = Object.entries(errors.value ?? {})
        .filter(([key]) => !(key === 'keep' && showKeepChoice.value))
        .flatMap(([, message]) => flattenMessages(message));

    return [...new Set(messages)];
});

const keepError = computed(() => flattenMessages(errors.value?.keep).join(' '));

const canMerge = computed(
    () => !!preview.value && blockers.value.length === 0 && confirmed.value && !processing.value && !!keep.value,
);

// If the default choice is blocked but the other one is clear, start on the clear one.
watch(preview, (value) => {
    if (!value) return;

    const other = keep.value === 'customer' ? 'supplier' : 'customer';

    if (blockersFor(keep.value).length > 0 && blockersFor(other).length === 0) keep.value = other;
});

// A different choice is a different confirmation.
watch(keep, () => {
    confirmed.value = false;
    errors.value = {};
});

function onMerge() {
    // `submit()` also holds a synchronous guard, so a double click cannot post twice.
    if (!canMerge.value || processing.value) return;

    submit(
        { customer_id: selected.value.customer.id, supplier_id: selected.value.supplier.id, keep: keep.value },
        { onSuccess: () => emit('close') },
    );
}

function onOpenChange(value) {
    if (!value && !processing.value) emit('close');
}
</script>

<template>
    <Modal
        :open="open"
        title="Merge customer and supplier"
        description="Use this when a customer and a supplier are the same real party. They get one ledger and stay both a customer and a supplier."
        size="xl"
        @update:open="onOpenChange"
    >
        <div class="space-y-4">
            <div class="grid gap-3 sm:grid-cols-2">
                <div v-for="side in SIDES" :key="side.type" class="min-w-0">
                    <p class="mb-1 text-xs font-semibold text-text-muted">{{ side.label }}</p>

                    <div
                        v-if="selected[side.type]"
                        class="flex h-9 items-center justify-between gap-2 border-[1.5px] border-primary bg-primary-tint px-3 text-[13px] text-text-strong"
                    >
                        <span class="min-w-0 truncate font-semibold">
                            {{ selected[side.type].name }}
                            <span v-if="selected[side.type].mobile_no" class="font-normal text-text-muted">{{ selected[side.type].mobile_no }}</span>
                        </span>
                        <button
                            type="button"
                            class="shrink-0 cursor-pointer text-text-muted transition-colors duration-150 hover:text-danger"
                            :aria-label="`Clear ${side.label.toLowerCase()}`"
                            @click="clearSide(side.type)"
                        >
                            <X class="h-4 w-4" />
                        </button>
                    </div>

                    <template v-else>
                        <Input
                            :model-value="query[side.type]"
                            :icon="Search"
                            :placeholder="`Search ${side.label.toLowerCase()} by name or mobile`"
                            autocomplete="off"
                            @update:model-value="(value) => onQuery(side.type, value)"
                        />
                        <ul
                            v-if="query[side.type].trim().length >= 2"
                            class="mt-1 max-h-56 overflow-y-auto border-[1.5px] border-border bg-bg-surface"
                        >
                            <li v-if="searching[side.type]" class="px-3 py-2 text-xs text-text-muted">Searching...</li>
                            <li v-else-if="results[side.type].length === 0" class="px-3 py-2 text-xs text-text-muted">No matching {{ side.label.toLowerCase() }}.</li>
                            <li v-for="row in results[side.type]" :key="row.id">
                                <button
                                    type="button"
                                    :disabled="row.is_combined"
                                    class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-[13px] transition-colors duration-150 enabled:cursor-pointer enabled:hover:bg-bg-subtle disabled:cursor-not-allowed disabled:text-text-faint"
                                    @click="pick(side.type, row)"
                                >
                                    <span class="min-w-0 truncate">
                                        <span class="font-semibold">{{ row.name }}</span>
                                        <span v-if="row.mobile_no" class="ml-2 text-xs text-text-muted">{{ row.mobile_no }}</span>
                                    </span>
                                    <span v-if="row.is_combined" class="shrink-0 bg-warning-bg px-2 py-0.5 text-[11px] font-bold text-warning-text">Already Both</span>
                                </button>
                            </li>
                        </ul>
                    </template>
                </div>
            </div>

            <p v-if="previewLoading" class="text-xs text-text-muted">Loading preview...</p>
            <p v-if="previewError" class="border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">{{ previewError }}</p>

            <template v-if="preview">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="card in cards" :key="card.type" class="min-w-0 border-[1.5px] border-border p-3">
                        <p class="text-[11px] font-bold uppercase text-text-muted">{{ card.label }}</p>
                        <p class="mt-0.5 truncate text-[14px] font-bold text-text-strong">{{ card.data.name }}</p>
                        <dl class="mt-2 space-y-1 text-xs text-text-base">
                            <div class="flex gap-2"><dt class="w-20 shrink-0 text-text-muted">Mobile</dt><dd class="min-w-0 break-words">{{ card.data.mobile_no || '-' }}</dd></div>
                            <div class="flex gap-2"><dt class="w-20 shrink-0 text-text-muted">Address</dt><dd class="min-w-0 break-words">{{ card.data.address || '-' }}</dd></div>
                            <div class="flex gap-2"><dt class="w-20 shrink-0 text-text-muted">TPIN</dt><dd class="min-w-0 break-words">{{ card.data.tpin || '-' }}</dd></div>
                            <div class="flex gap-2">
                                <dt class="w-20 shrink-0 text-text-muted">Outstanding</dt>
                                <dd class="min-w-0 font-semibold">{{ describeNet(card.data.side, card.data.net_abs) }}</dd>
                            </div>
                            <div class="flex gap-2"><dt class="w-20 shrink-0 text-text-muted">Ledger lines</dt><dd>{{ card.data.line_count }}</dd></div>
                            <div class="flex gap-2">
                                <dt class="w-20 shrink-0 text-text-muted">Documents</dt>
                                <dd class="min-w-0">
                                    <template v-if="documentLines(card.data.document_counts).length">
                                        <span v-for="line in documentLines(card.data.document_counts)" :key="line" class="block">{{ line }}</span>
                                    </template>
                                    <template v-else>None</template>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <p v-if="preview.combined" class="bg-bg-subtle px-3 py-2 text-[13px] text-text-strong">
                    Combined outstanding after merge:
                    <span class="font-bold">{{ describeNet(preview.combined.side, preview.combined.net_abs) }}</span>
                </p>

                <ul v-if="blockers.length" class="space-y-1 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                    <li v-for="message in blockers" :key="message">{{ message }}</li>
                </ul>
                <ul v-if="warnings.length" class="space-y-1 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-sm text-warning-text">
                    <li v-for="message in warnings" :key="message">{{ message }}</li>
                </ul>

                <template v-if="showKeepChoice">
                    <fieldset>
                        <legend class="mb-1.5 text-xs font-semibold text-text-muted">Keep the details and ledger of</legend>
                        <div class="space-y-1.5">
                            <label v-for="side in SIDES" :key="side.type" class="flex cursor-pointer items-center gap-2 text-[13px] text-text-base">
                                <input v-model="keep" type="radio" name="merge-keep" :value="side.type" class="size-4 shrink-0" />
                                {{ side.keepLabel }}
                                <span v-if="blockersFor(side.type).length" class="shrink-0 text-[11px] font-bold text-danger">Not possible</span>
                            </label>
                        </div>
                        <p v-if="keepError" class="mt-1 text-xs text-danger" role="alert">{{ keepError }}</p>
                    </fieldset>

                    <p
                        v-if="blockers.length === 0"
                        class="border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-xs leading-relaxed text-warning-text"
                    >
                        This cannot be undone from the screen. Other users should refresh any sales or purchase screens they have open.
                    </p>

                    <CheckboxField
                        v-if="blockers.length === 0"
                        id="merge-confirm"
                        v-model="confirmed"
                        label="I confirm these two records are the same party"
                        :hint-as-tooltip="false"
                    />
                </template>
            </template>

            <ul v-if="errorMessages.length" class="space-y-1 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger" role="alert">
                <li v-for="message in errorMessages" :key="message">{{ message }}</li>
            </ul>
        </div>

        <template #footer>
            <Button variant="secondary" tone="purple" type="button" :disabled="processing" @click="emit('close')">Cancel</Button>
            <Button type="button" :disabled="!canMerge" :loading="processing" @click="onMerge">Merge</Button>
        </template>
    </Modal>
</template>
