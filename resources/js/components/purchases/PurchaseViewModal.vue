<script setup>
import { computed, ref, watch } from 'vue';
import { AlertCircle, CreditCard, FileText, MapPin, Phone, Printer, Store, User } from '@lucide/vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import { formatMoney, formatQuantity, formatRate, isZeroMoney, parseQuantity } from '@/lib/money';
import { formatBsDate, todayInKathmandu } from '@/lib/format';
import { usePermissions } from '@/composables/usePermissions';

const props = defineProps({
    open: { type: Boolean, default: false },
    // The index row: enough to open instantly; the full bill is fetched from
    // the show route (GET /purchases/{id}, JSON) and replaces it.
    purchase: { type: Object, default: null },
});

const emit = defineEmits(['update:open']);

const { can } = usePermissions();

const paymentModeLabels = {
    cash: 'Cash',
    bank: 'Bank',
    partial: 'Partial',
    credit: 'Credit',
};

const detail = ref(null);
const loading = ref(false);
const loadFailed = ref(false);
// Bumped on every open/close/id change so a superseded response is ignored.
let requestToken = 0;

// cancelled_at is a UTC timestamp; show its Nepal (BS) calendar date.
function formatCancelledAt(value) {
    const moment = new Date(value);
    if (Number.isNaN(moment.getTime())) return '-';

    return `${formatBsDate(todayInKathmandu(moment)) || '-'} BS`;
}

watch(
    () => [props.open, props.purchase?.id],
    async ([isOpen, id]) => {
        const token = ++requestToken;
        detail.value = null;
        loadFailed.value = false;
        loading.value = false;
        if (!isOpen || !id) return;

        loading.value = true;
        try {
            const response = await fetch(`/purchases/${id}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('failed');
            const data = await response.json();
            if (token === requestToken) detail.value = data;
        } catch {
            if (token === requestToken) loadFailed.value = true;
        } finally {
            if (token === requestToken) loading.value = false;
        }
    },
    { immediate: true },
);

const bill = computed(() => detail.value);

const modalTitle = computed(() => {
    const row = bill.value ?? props.purchase;
    if (!row) return 'Purchase details';

    return `Purchase Bill · ${row.purchase_number ?? `#${row.id}`}`;
});

const printUrl = computed(() => (props.purchase ? `/purchases/${props.purchase.id}/print` : '#'));

function hasBonusQuantity(line) {
    if (!line.bonus_quantity) return false;
    const parsed = parseQuantity(line.bonus_quantity);

    return parsed.ok && parsed.value !== '0.0000';
}

function nonZero(value) {
    return !!value && !isZeroMoney(value);
}

function close() {
    emit('update:open', false);
}
</script>

<template>
    <Modal :open="open" :title="modalTitle" size="xl" @update:open="(val) => emit('update:open', val)">
        <div v-if="loading && !bill" class="py-10 text-center text-sm text-text-muted">Loading purchase...</div>
        <div v-else-if="loadFailed" class="py-10 text-center text-sm text-danger">Could not load this purchase. Please try again.</div>

        <div v-else-if="bill" class="flex flex-col gap-4 text-text-base">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border-soft pb-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Badge :variant="bill.status === 'cancelled' ? 'danger' : 'success'">
                        {{ bill.status === 'cancelled' ? 'Cancelled' : 'Posted' }}
                    </Badge>
                    <Badge variant="neutral">Payment: {{ paymentModeLabels[bill.payment_mode] ?? bill.payment_mode }}</Badge>
                    <Badge v-if="bill.branch?.name" variant="neutral">Branch: {{ bill.branch.name }}</Badge>
                </div>

                <div class="text-xs text-text-muted">
                    <span>Date: </span>
                    <strong class="text-text-strong">{{ formatBsDate(bill.date) || '-' }} BS</strong>
                    <span class="mx-1">·</span>
                    <span>{{ bill.date }} AD</span>
                </div>
            </div>

            <div v-if="bill.status === 'cancelled'" class="rounded border border-danger-border bg-danger-bg p-3 text-xs text-danger">
                <div class="flex items-center gap-1.5 font-bold">
                    <AlertCircle class="h-4 w-4 shrink-0" />
                    <span>This purchase was cancelled</span>
                </div>
                <p v-if="bill.cancel_reason" class="mt-1"><span class="font-semibold">Reason:</span> {{ bill.cancel_reason }}</p>
                <p v-if="bill.canceller?.name" class="mt-0.5 text-text-muted">Cancelled by: {{ bill.canceller.name }}</p>
                <p v-if="bill.cancelled_at" class="mt-0.5 text-text-muted">Cancelled on: {{ formatCancelledAt(bill.cancelled_at) }}</p>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3">
                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <User class="h-3.5 w-3.5 text-primary" />
                        <span>Supplier Details</span>
                    </div>
                    <div class="text-sm font-semibold text-text-strong">{{ bill.supplier?.name ?? '-' }}</div>
                    <div v-if="bill.pan_number || bill.supplier?.tpin" class="mt-1 flex items-center gap-1 text-xs text-text-muted">
                        <span class="font-medium">PAN / VAT:</span>
                        <span class="font-mono text-text-base">{{ bill.pan_number || bill.supplier?.tpin }}</span>
                    </div>
                    <div v-if="bill.supplier?.address" class="mt-0.5 flex items-start gap-1 text-xs text-text-muted">
                        <MapPin class="mt-0.5 h-3 w-3 shrink-0 text-text-faint" />
                        <span>{{ bill.supplier.address }}</span>
                    </div>
                    <div v-if="bill.supplier?.mobile_no" class="mt-0.5 flex items-center gap-1 text-xs text-text-muted">
                        <Phone class="h-3 w-3 shrink-0 text-text-faint" />
                        <span>{{ bill.supplier.mobile_no }}</span>
                    </div>
                </div>

                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <FileText class="h-3.5 w-3.5 text-primary" />
                        <span>Bill Metadata</span>
                    </div>
                    <div class="grid grid-cols-2 gap-y-1 text-xs">
                        <span class="text-text-muted">Purchase #:</span>
                        <span class="font-semibold text-text-strong">{{ bill.purchase_number ?? '-' }}</span>

                        <span class="text-text-muted">Supplier bill #:</span>
                        <span class="text-text-base">{{ bill.bill_number ?? '-' }}</span>

                        <template v-if="bill.chalani_number">
                            <span class="text-text-muted">Chalani #:</span>
                            <span class="text-text-base">{{ bill.chalani_number }}</span>
                        </template>

                        <template v-if="bill.project">
                            <span class="text-text-muted">Project:</span>
                            <span class="text-text-base">{{ bill.project.code }} - {{ bill.project.name }}</span>
                        </template>

                        <span class="text-text-muted">Created By:</span>
                        <span class="text-text-base">{{ bill.creator?.name ?? '-' }}</span>
                    </div>
                </div>

                <div class="rounded border border-border-soft bg-bg-subtle p-3 sm:col-span-2 md:col-span-1">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <Store class="h-3.5 w-3.5 text-primary" />
                        <span>Context</span>
                    </div>
                    <div class="grid grid-cols-2 gap-y-1 text-xs">
                        <span class="text-text-muted">Store:</span>
                        <span class="text-text-base">{{ bill.store?.name ?? '-' }}</span>
                    </div>
                </div>
            </div>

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
                        <tr v-if="!bill.lines || bill.lines.length === 0">
                            <td colspan="8" class="px-3 py-4 text-center text-text-muted">No line items</td>
                        </tr>
                        <tr v-for="(line, idx) in bill.lines ?? []" :key="line.id ?? idx" class="transition-colors hover:bg-bg-subtle">
                            <td class="px-3 py-2 text-center text-text-muted">{{ idx + 1 }}</td>
                            <td class="px-3 py-2">
                                <div class="font-semibold text-text-strong">{{ line.item?.name ?? 'Item' }}</div>
                                <div v-if="line.item?.hs_code" class="text-[11px] text-text-faint">HS: {{ line.item.hs_code }}</div>
                                <div v-if="line.note" class="text-[11px] text-text-faint">{{ line.note }}</div>
                            </td>
                            <td class="px-3 py-2 text-text-muted">{{ line.item_unit?.name ?? line.item?.unit ?? '-' }}</td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums]">
                                <div class="font-medium text-text-strong">{{ formatQuantity(line.quantity) }}</div>
                                <div v-if="hasBonusQuantity(line)" class="text-[10px] font-bold text-success">+{{ formatQuantity(line.bonus_quantity) }} free</div>
                            </td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums] text-text-base">{{ formatRate(line.rate) }}</td>
                            <td class="px-3 py-2 text-right [font-variant-numeric:tabular-nums] text-text-muted">
                                <span v-if="nonZero(line.discount_amount)">{{ formatMoney(line.discount_amount) }}</span>
                                <span v-else class="text-text-faint">-</span>
                            </td>
                            <td class="px-3 py-2 text-center">
                                <span
                                    :class="[
                                        'inline-block px-1.5 py-0.5 text-[10px] font-semibold',
                                        line.vatable ? 'bg-primary-tint text-primary' : 'bg-bg-muted text-text-muted',
                                    ]"
                                >
                                    {{ line.vatable ? 'VAT' : 'Exempt' }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right font-semibold [font-variant-numeric:tabular-nums] text-text-strong">{{ formatMoney(line.line_total) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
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
                            <div v-if="nonZero(bill.cash_amount)" class="flex items-center justify-between">
                                <span class="text-text-muted">Cash Paid:</span>
                                <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.cash_amount) }}</span>
                            </div>
                            <div v-if="nonZero(bill.bank_amount)" class="flex items-center justify-between">
                                <span class="text-text-muted">Bank Paid:</span>
                                <span class="font-mono text-text-base">
                                    Rs. {{ formatMoney(bill.bank_amount) }}
                                    <span v-if="bill.bank_account?.name" class="text-text-muted">({{ bill.bank_account.name }})</span>
                                </span>
                            </div>
                            <div v-if="nonZero(bill.tds_amount)" class="flex items-center justify-between">
                                <span class="text-text-muted">TDS Withheld:</span>
                                <span class="font-mono text-danger">
                                    - Rs. {{ formatMoney(bill.tds_amount) }}
                                    <span v-if="bill.tds_account?.name" class="text-text-muted">({{ bill.tds_account.name }})</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div v-if="bill.narration" class="rounded border border-border-soft bg-bg-subtle p-3">
                        <div class="mb-1 text-[11px] font-bold tracking-wider text-text-muted uppercase">Narration</div>
                        <p class="text-xs text-text-base">{{ bill.narration }}</p>
                    </div>
                </div>

                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 text-[11px] font-bold tracking-wider text-text-muted uppercase">Bill Summary</div>
                    <div class="flex flex-col gap-1.5 text-xs">
                        <div v-if="nonZero(bill.header_discount_amount)" class="flex items-center justify-between text-text-muted">
                            <span>Header Discount:</span>
                            <span class="font-mono text-danger">- Rs. {{ formatMoney(bill.header_discount_amount) }}</span>
                        </div>
                        <div class="flex items-center justify-between text-text-muted">
                            <span>Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.taxable_amount) }}</span>
                        </div>
                        <div v-if="nonZero(bill.nontaxable_amount)" class="flex items-center justify-between text-text-muted">
                            <span>Non-Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.nontaxable_amount) }}</span>
                        </div>
                        <div class="flex items-center justify-between text-text-muted">
                            <span>VAT ({{ formatRate(bill.vat_rate) }}%):</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.vat_amount) }}</span>
                        </div>
                        <div v-if="nonZero(bill.round_off)" class="flex items-center justify-between text-text-muted">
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
        </div>

        <template #footer>
            <div class="flex w-full items-center justify-between gap-3">
                <div>
                    <Button
                        v-if="purchase && can('purchases.print')"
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

                <Button variant="secondary" tone="neutral" @click="close">Close</Button>
            </div>
        </template>
    </Modal>
</template>
