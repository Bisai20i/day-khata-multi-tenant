<script setup>
import { computed, ref, watch } from 'vue';
import { AlertCircle, CreditCard, FileText, History, Lock, MapPin, Pencil, Phone, Printer, Store, User } from '@lucide/vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import CbmsSyncBadge from '@/components/sales/CbmsSyncBadge.vue';
import { formatMoney, formatQuantity, formatRate, isZeroMoney, parseQuantity } from '@/lib/money';
import { formatBsDate, formatKathmanduDateTime } from '@/lib/format';
import { usePermissions } from '@/composables/usePermissions';

const props = defineProps({
    open: { type: Boolean, default: false },
    // The index row: enough to open instantly; GET /sales/{id} (JSON) then adds
    // print_history, edit_blockers and the replacement/credit-note links.
    sale: { type: Object, default: null },
});

const emit = defineEmits(['update:open']);

const { can } = usePermissions();

const detail = ref(null);
// Bumped on every open/close/id change so a superseded response is ignored.
let requestToken = 0;

watch(
    () => [props.open, props.sale?.id],
    async ([isOpen, id]) => {
        const token = ++requestToken;
        detail.value = null;
        if (!isOpen || !id) return;

        try {
            const response = await fetch(`/sales/${id}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('failed');
            const data = await response.json();
            if (token === requestToken) detail.value = data;
        } catch {
            // Keep showing the list row; the extra sections simply stay hidden.
        }
    },
    { immediate: true },
);

// The row, overlaid with the freshly fetched bill once it arrives.
const bill = computed(() => (props.sale ? { ...props.sale, ...(detail.value ?? {}) } : null));

const printHistory = computed(() => bill.value?.print_history ?? []);
const irdLocked = computed(() => !!bill.value?.ird_locked);
// A printed bill explains why it cannot be corrected (the generic edit blocker
// would only repeat "correct it with a credit note").
const editBlockers = computed(() => {
    if (!irdLocked.value) return bill.value?.edit_blockers ?? [];
    const reasons = bill.value?.correction_blockers ?? [];
    if (reasons.length > 0) return reasons;
    return can('sales.correct') ? [] : ['You do not have permission to correct issued sales bills.'];
});
// A printed bill is only corrected; any other posted bill is edited when allowed.
const canCorrect = computed(() => irdLocked.value && !!bill.value?.can_correct);
const canEdit = computed(() => !irdLocked.value && bill.value?.status === 'posted' && !!bill.value?.can_edit && can('sales.edit'));

function copyLabel(copyNumber) {
    return copyNumber <= 1 ? 'Original' : `Copy of Original - ${copyNumber - 1}`;
}

const invoiceTypeLabels = {
    full: 'Full Tax Invoice',
    abbreviated: 'Abbreviated Tax Invoice',
    pan: 'PAN Invoice',
};

const paymentModeLabels = {
    cash: 'Cash',
    bank: 'Bank',
    partial: 'Partial',
    credit: 'Credit',
};

const modalTitle = computed(() => {
    if (!bill.value) return 'Sale details';
    const type = invoiceTypeLabels[bill.value.invoice_type] ?? 'Invoice';
    const num = bill.value.invoice_number ?? `#${bill.value.id}`;

    return `${type} · ${num}`;
});

const buyerName = computed(() => {
    if (!bill.value) return '-';

    return bill.value.buyer_name || bill.value.customer?.name || 'Walk-in Customer';
});

const buyerPan = computed(() => {
    if (!bill.value) return null;

    return bill.value.buyer_pan || bill.value.customer?.tpin || null;
});

const buyerAddress = computed(() => {
    if (!bill.value) return null;

    return bill.value.buyer_address || bill.value.customer?.address || null;
});

const buyerPhone = computed(() => {
    if (!bill.value) return null;

    return bill.value.customer?.mobile_no || null;
});

const printUrl = computed(() => {
    if (!bill.value) return '#';

    return `/sales/${bill.value.id}/print`;
});

function hasBonusQuantity(line) {
    if (!line.bonus_quantity) return false;
    const parsed = parseQuantity(line.bonus_quantity);

    return parsed.ok && parsed.value !== '0.0000';
}

function hasLineDiscount(line) {
    return line.discount_amount && !isZeroMoney(line.discount_amount);
}

function hasHeaderDiscount() {
    return bill.value?.discount_amount && !isZeroMoney(bill.value.discount_amount);
}

function hasRoundOff() {
    return bill.value?.round_off && !isZeroMoney(bill.value.round_off);
}

function hasTds() {
    return bill.value?.tds_amount && !isZeroMoney(bill.value.tds_amount);
}

function hasNontaxable() {
    return bill.value?.nontaxable_amount && !isZeroMoney(bill.value.nontaxable_amount);
}

function close() {
    emit('update:open', false);
}
</script>

<template>
    <Modal
        :open="open"
        :title="modalTitle"
        size="xl"
        @update:open="(val) => emit('update:open', val)"
    >
        <div v-if="bill" class="flex flex-col gap-4 text-text-base">
            <!-- Status & Meta Header Banner -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border-soft pb-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Badge :variant="bill.status === 'cancelled' ? 'danger' : 'success'">
                        {{ bill.status === 'cancelled' ? 'Cancelled' : 'Posted' }}
                    </Badge>
                    <Badge v-if="irdLocked" variant="neutral" title="Printed or sent to IRD - cannot be edited">
                        <Lock class="h-2.5 w-2.5" />
                        Printed
                    </Badge>
                    <CbmsSyncBadge :status="bill.cbms_status" />
                    <Badge variant="neutral">
                        {{ invoiceTypeLabels[bill.invoice_type] ?? bill.invoice_type }}
                    </Badge>
                    <Badge variant="neutral">
                        Payment: {{ paymentModeLabels[bill.payment_mode] ?? bill.payment_mode }}
                    </Badge>
                    <Badge v-if="bill.branch?.name" variant="neutral">
                        Branch: {{ bill.branch.name }}
                    </Badge>
                </div>

                <div class="text-xs text-text-muted">
                    <span>Date: </span>
                    <strong class="text-text-strong">{{ formatBsDate(bill.date) || '-' }} BS</strong>
                    <span class="mx-1">·</span>
                    <span>{{ bill.date }} AD</span>
                </div>
            </div>

            <!-- Cancelled Notice (if cancelled) -->
            <div v-if="bill.status === 'cancelled'" class="rounded border border-danger-border bg-danger-bg p-3 text-xs text-danger">
                <div class="flex items-center gap-1.5 font-bold">
                    <AlertCircle class="h-4 w-4 shrink-0" />
                    <span>This sale invoice was cancelled</span>
                </div>
                <p v-if="bill.cancel_reason" class="mt-1">
                    <span class="font-semibold">Reason:</span> {{ bill.cancel_reason }}
                </p>
                <p v-if="bill.cancelled_at" class="mt-0.5 text-text-muted">
                    Cancelled at: {{ bill.cancelled_at }}
                </p>
            </div>

            <!-- IRD CBMS sync needs attention (read-only: central admins retry) -->
            <div v-if="bill.cbms_needs_attention" class="rounded border border-border-soft bg-warning-bg p-3 text-xs text-warning-text">
                <p class="font-semibold">IRD sync needs attention - contact your administrator.</p>
            </div>

            <!-- IRD credit-note / replacement links -->
            <div v-if="bill.credit_note_kind || bill.replaces_invoice_number || bill.replacement_invoice_number" class="flex flex-col gap-0.5 rounded border border-border-soft bg-bg-subtle p-3 text-xs text-text-base">
                <p v-if="bill.replaces_invoice_number">Replaces invoice <strong class="text-text-strong">{{ bill.replaces_invoice_number }}</strong></p>
                <p v-if="bill.replacement_invoice_number">Replaced by invoice <strong class="text-text-strong">{{ bill.replacement_invoice_number }}</strong></p>
                <p v-if="bill.credit_note_kind === 'cancellation'" class="font-semibold text-danger">Cancelled by credit note</p>
            </div>

            <!-- Buyer & Invoice Information Grid -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3">
                <!-- Buyer Details -->
                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <User class="h-3.5 w-3.5 text-primary" />
                        <span>Buyer Details</span>
                    </div>
                    <div class="text-sm font-semibold text-text-strong">{{ buyerName }}</div>
                    <div v-if="buyerPan" class="mt-1 flex items-center gap-1 text-xs text-text-muted">
                        <span class="font-medium">PAN / VAT:</span>
                        <span class="font-mono text-text-base">{{ buyerPan }}</span>
                    </div>
                    <div v-if="buyerAddress" class="mt-0.5 flex items-start gap-1 text-xs text-text-muted">
                        <MapPin class="mt-0.5 h-3 w-3 shrink-0 text-text-faint" />
                        <span>{{ buyerAddress }}</span>
                    </div>
                    <div v-if="buyerPhone" class="mt-0.5 flex items-center gap-1 text-xs text-text-muted">
                        <Phone class="h-3 w-3 shrink-0 text-text-faint" />
                        <span>{{ buyerPhone }}</span>
                    </div>
                </div>

                <!-- Invoice Details -->
                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <FileText class="h-3.5 w-3.5 text-primary" />
                        <span>Invoice Metadata</span>
                    </div>
                    <div class="grid grid-cols-2 gap-y-1 text-xs">
                        <span class="text-text-muted">Invoice #:</span>
                        <span class="font-semibold text-text-strong">{{ bill.invoice_number ?? '-' }}</span>

                        <span class="text-text-muted">Fiscal Year:</span>
                        <span class="text-text-base">{{ bill.fiscal_year?.name ?? '-' }}</span>

                        <span v-if="bill.project" class="text-text-muted">Project:</span>
                        <span v-if="bill.project" class="text-text-base">{{ bill.project.code }} - {{ bill.project.name }}</span>

                        <span v-if="bill.chalani_number" class="text-text-muted">Chalani #:</span>
                        <span v-if="bill.chalani_number" class="text-text-base">{{ bill.chalani_number }}</span>

                        <span class="text-text-muted">Created By:</span>
                        <span class="text-text-base">{{ bill.creator?.name ?? '-' }}</span>
                    </div>
                </div>

                <!-- Operational Context -->
                <div class="rounded border border-border-soft bg-bg-subtle p-3 sm:col-span-2 md:col-span-1">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <Store class="h-3.5 w-3.5 text-primary" />
                        <span>Context & Agent</span>
                    </div>
                    <div class="grid grid-cols-2 gap-y-1 text-xs">
                        <span class="text-text-muted">Store:</span>
                        <span class="text-text-base">{{ bill.store?.name ?? '-' }}</span>

                        <span class="text-text-muted">Sales Agent:</span>
                        <span class="text-text-base">{{ bill.agent?.name ?? '-' }}</span>

                        <span v-if="bill.commission_amount && !isZeroMoney(bill.commission_amount)" class="text-text-muted">Commission:</span>
                        <span v-if="bill.commission_amount && !isZeroMoney(bill.commission_amount)" class="font-mono text-text-base">Rs. {{ formatMoney(bill.commission_amount) }}</span>
                    </div>
                </div>
            </div>

            <!-- Line Items Table -->
            <div class="overflow-x-auto rounded border border-border-soft">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-border bg-bg-muted text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <tr>
                            <th class="w-10 px-3 py-2 text-center">S.N.</th>
                            <th class="px-3 py-2">Item Description</th>
                            <th class="w-20 px-3 py-2">Unit</th>
                            <th class="w-24 px-3 py-2 text-right">Qty</th>
                            <th class="w-28 px-3 py-2 text-right">Rate (Rs.)</th>
                            <th class="w-24 px-3 py-2 text-right">Discount</th>
                            <th class="w-20 px-3 py-2 text-center">VAT</th>
                            <th class="w-32 px-3 py-2 text-right">Total (Rs.)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft bg-bg-surface">
                        <tr v-for="(line, idx) in bill.lines" :key="line.id ?? idx" class="transition-colors hover:bg-bg-subtle">
                            <td class="px-3 py-2 text-center text-text-muted">{{ idx + 1 }}</td>
                            <td class="px-3 py-2">
                                <div class="font-semibold text-text-strong">{{ line.item?.name ?? 'Item' }}</div>
                                <div v-if="line.item?.code || line.item?.hs_code" class="text-[11px] text-text-faint">
                                    <span v-if="line.item?.code">Code: {{ line.item.code }}</span>
                                    <span v-if="line.item?.code && line.item?.hs_code" class="mx-1">·</span>
                                    <span v-if="line.item?.hs_code">HS: {{ line.item.hs_code }}</span>
                                </div>
                            </td>
                            <td class="px-3 py-2 text-text-muted">
                                {{ line.item_unit?.name ?? line.item?.unit ?? '-' }}
                            </td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums]">
                                <div class="font-medium text-text-strong">{{ formatQuantity(line.quantity) }}</div>
                                <div v-if="hasBonusQuantity(line)" class="text-[10px] font-bold text-success">
                                    +{{ formatQuantity(line.bonus_quantity) }} free
                                </div>
                            </td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums] text-text-base">
                                {{ formatRate(line.rate) }}
                            </td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums] text-text-muted">
                                <span v-if="hasLineDiscount(line)">{{ formatMoney(line.discount_amount) }}</span>
                                <span v-else class="text-text-faint">-</span>
                            </td>
                            <td class="px-3 py-2 text-center">
                                <span
                                    :class="[
                                        'inline-block px-1.5 py-0.5 text-[10px] font-semibold',
                                        line.vatable ? 'bg-primary-tint text-primary' : 'bg-bg-muted text-text-muted',
                                    ]"
                                >
                                    {{ line.vatable ? '13%' : 'Exempt' }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right font-semibold [font-variant-numeric:tabular-nums] text-text-strong">
                                {{ formatMoney(line.line_total) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Totals & Payment Breakdown -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <!-- Left: Settlement & Narration -->
                <div class="flex flex-col gap-3">
                    <div class="rounded border border-border-soft bg-bg-subtle p-3">
                        <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                            <CreditCard class="h-3.5 w-3.5 text-primary" />
                            <span>Payment & Settlement</span>
                        </div>
                        <div class="flex flex-col gap-1.5 text-xs">
                            <div class="flex items-center justify-between">
                                <span class="text-text-muted">Payment Mode:</span>
                                <span class="font-semibold text-text-strong">{{ paymentModeLabels[bill.payment_mode] ?? bill.payment_mode }}</span>
                            </div>

                            <div v-if="bill.cash_amount && !isZeroMoney(bill.cash_amount)" class="flex items-center justify-between">
                                <span class="text-text-muted">Cash Tendered:</span>
                                <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.cash_amount) }}</span>
                            </div>

                            <div v-if="bill.bank_amount && !isZeroMoney(bill.bank_amount)" class="flex items-center justify-between">
                                <span class="text-text-muted">Bank Transfer:</span>
                                <span class="font-mono text-text-base">
                                    Rs. {{ formatMoney(bill.bank_amount) }}
                                    <span v-if="bill.bank_account?.name" class="text-text-muted">({{ bill.bank_account.name }})</span>
                                </span>
                            </div>

                            <div v-if="hasTds()" class="flex items-center justify-between">
                                <span class="text-text-muted">TDS Withheld:</span>
                                <span class="font-mono text-danger">
                                    - Rs. {{ formatMoney(bill.tds_amount) }}
                                    <span v-if="bill.tds_account?.name" class="text-text-muted">({{ bill.tds_account.name }})</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Narration note -->
                    <div v-if="bill.narration" class="rounded border border-border-soft bg-bg-subtle p-3">
                        <div class="mb-1 text-[11px] font-bold tracking-wider text-text-muted uppercase">Narration</div>
                        <p class="text-xs text-text-base">{{ bill.narration }}</p>
                    </div>
                </div>

                <!-- Right: Financial Summary / Totals Breakdown -->
                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 text-[11px] font-bold tracking-wider text-text-muted uppercase">Bill Summary</div>
                    <div class="flex flex-col gap-1.5 text-xs">
                        <div v-if="hasHeaderDiscount()" class="flex items-center justify-between text-text-muted">
                            <span>Header Discount:</span>
                            <span class="font-mono text-danger">- Rs. {{ formatMoney(bill.discount_amount) }}</span>
                        </div>

                        <div class="flex items-center justify-between text-text-muted">
                            <span>Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.taxable_amount) }}</span>
                        </div>

                        <div v-if="hasNontaxable()" class="flex items-center justify-between text-text-muted">
                            <span>Non-Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.nontaxable_amount) }}</span>
                        </div>

                        <div class="flex items-center justify-between text-text-muted">
                            <span>VAT ({{ formatRate(bill.vat_rate) }}%):</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.vat_amount) }}</span>
                        </div>

                        <div v-if="hasRoundOff()" class="flex items-center justify-between text-text-muted">
                            <span>Round Off:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.round_off) }}</span>
                        </div>

                        <div class="mt-2 flex items-center justify-between border-t border-border pt-2 text-sm font-bold text-text-strong">
                            <span>Grand Total:</span>
                            <span class="font-mono text-base text-primary">Rs. {{ formatMoney(bill.total) }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Print history (IRD): who printed which copy, when, how -->
            <div v-if="printHistory.length > 0" class="rounded border border-border-soft">
                <div class="flex items-center gap-1.5 border-b border-border bg-bg-muted px-3 py-2 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                    <History class="h-3.5 w-3.5 text-primary" />
                    <span>Print history</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="border-b border-border text-[11px] font-bold tracking-wider text-text-muted uppercase">
                            <tr>
                                <th class="px-3 py-1.5">Copy</th>
                                <th class="px-3 py-1.5">Printed at</th>
                                <th class="px-3 py-1.5">By</th>
                                <th class="px-3 py-1.5">Method</th>
                                <th class="px-3 py-1.5">IP</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border-soft bg-bg-surface">
                            <tr v-for="entry in printHistory" :key="entry.copy_number">
                                <td class="px-3 py-1.5 font-semibold text-text-strong">{{ copyLabel(entry.copy_number) }}</td>
                                <td class="px-3 py-1.5 text-text-base [font-variant-numeric:tabular-nums]">{{ formatKathmanduDateTime(entry.printed_at) || '-' }}</td>
                                <td class="px-3 py-1.5 text-text-base">{{ entry.printed_by_name ?? '-' }}</td>
                                <td class="px-3 py-1.5 text-text-muted">{{ entry.method ?? '-' }}</td>
                                <td class="px-3 py-1.5 font-mono text-text-muted">{{ entry.ip_address ?? '-' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <template #footer>
            <div class="flex w-full items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="canCorrect || canEdit"
                        variant="primary"
                        tone="purple"
                        as="a"
                        :href="`/sales/${bill.id}/edit`"
                    >
                        <Pencil class="size-4" />
                        {{ canCorrect ? 'Correct' : 'Edit' }}
                    </Button>
                    <p v-else-if="bill?.status === 'posted' && editBlockers.length > 0" class="max-w-md text-xs text-text-muted">
                        {{ editBlockers.join(' ') }}
                    </p>
                    <Button
                        v-if="bill && can('sales.print')"
                        variant="secondary"
                        tone="neutral"
                        as="a"
                        :href="printUrl"
                        target="_blank"
                        rel="noopener"
                    >
                        <Printer class="size-4" />
                        Print Bill
                    </Button>
                </div>

                <Button variant="secondary" tone="neutral" @click="close">
                    Close
                </Button>
            </div>
        </template>
    </Modal>
</template>
