<script setup>
import { computed } from 'vue';
import { AlertCircle, CreditCard, FileText, Printer, User } from '@lucide/vue';
import Modal from '@/components/ui/Modal.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import { useBranchLabel } from '@/composables/useBranchLabel';
import { usePermissions } from '@/composables/usePermissions';
import { formatMoney, formatRate, isZeroMoney } from '@/lib/money';
import { formatBsDate, todayInKathmandu } from '@/lib/format';

/**
 * Read-only details of one capital or service bill, built entirely from the
 * list row (the index action already loads its lines, supplier, project,
 * branch and settlements). A branch-restricted user sees the settlements paid
 * from branches they cannot see only as one sum (`settled_in_other_branches`).
 */
const props = defineProps({
    // The list row being viewed; null closes the modal.
    capitalPurchase: { type: Object, default: null },
    // Bank ledgers ({ id, code, name }), to name the account a payment used.
    accounts: { type: Array, default: () => [] },
});

const emit = defineEmits(['close']);

const { can } = usePermissions();
const { label, plural } = useBranchLabel();

const typeLabels = { capital: 'Capital', service: 'Service' };
const paymentModeLabels = { cash: 'Cash', bank: 'Bank', partial: 'Partial', credit: 'Credit' };

const bill = computed(() => props.capitalPurchase);
const isCancelled = computed(() => bill.value?.status === 'cancelled');
const lines = computed(() => bill.value?.lines ?? []);
// Same order as the print view: by date, then id.
const settlements = computed(() => [...(bill.value?.settlements ?? [])].sort((a, b) => a.date.localeCompare(b.date) || a.id - b.id));
// The form can leave a bank account on a cash or credit bill; it was not used.
const usesBank = computed(() => ['bank', 'partial'].includes(bill.value?.payment_mode));
const settledInOtherBranches = computed(() => bill.value?.settled_in_other_branches ?? null);
const supplierPan = computed(() => bill.value?.supplier_pan || bill.value?.supplier?.tpin || null);

const voucherNumber = computed(() => {
    const voucher = bill.value?.journal_voucher;
    if (!voucher?.voucher_number) return null;
    const series = voucher.series_branch?.series_code;

    return series ? `${series}-${voucher.voucher_number}` : voucher.voucher_number;
});

function accountName(id) {
    return props.accounts.find((account) => account.id === id)?.name ?? null;
}

function nonZero(value) {
    return !!value && !isZeroMoney(value);
}

// cancelled_at is a UTC timestamp; show its Nepal (BS) calendar date.
function formatCancelledAt(value) {
    const moment = new Date(value);
    if (Number.isNaN(moment.getTime())) return '-';

    return `${formatBsDate(todayInKathmandu(moment)) || '-'} BS`;
}
</script>

<template>
    <Modal
        :open="!!bill"
        :title="bill ? `${typeLabels[bill.type] ?? bill.type} Purchase · ${bill.bill_number ?? `#${bill.id}`}` : 'Purchase details'"
        size="xl"
        @update:open="(value) => { if (!value) emit('close'); }"
    >
        <div v-if="bill" class="flex flex-col gap-4 text-text-base">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border-soft pb-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Badge :variant="isCancelled ? 'danger' : 'success'">{{ isCancelled ? 'Cancelled' : 'Posted' }}</Badge>
                    <Badge variant="neutral">Type: {{ typeLabels[bill.type] ?? bill.type }}</Badge>
                    <Badge variant="neutral">Payment: {{ paymentModeLabels[bill.payment_mode] ?? bill.payment_mode }}</Badge>
                    <Badge v-if="bill.branch?.name" variant="neutral">{{ label() }}: {{ bill.branch.name }}</Badge>
                </div>
                <div class="text-xs text-text-muted">
                    <span>Date: </span>
                    <strong class="text-text-strong">{{ formatBsDate(bill.date) || '-' }} BS</strong>
                    <span class="mx-1">·</span>
                    <span>{{ bill.date }} AD</span>
                </div>
            </div>

            <div v-if="isCancelled" class="rounded border border-danger-border bg-danger-bg p-3 text-xs text-danger">
                <div class="flex items-center gap-1.5 font-bold">
                    <AlertCircle class="h-4 w-4 shrink-0" />
                    <span>This purchase was cancelled</span>
                </div>
                <p v-if="bill.cancel_reason" class="mt-1 break-words"><span class="font-semibold">Reason:</span> {{ bill.cancel_reason }}</p>
                <p v-if="bill.canceller?.name" class="mt-0.5 text-text-muted">Cancelled by: {{ bill.canceller.name }}</p>
                <p v-if="bill.cancelled_at" class="mt-0.5 text-text-muted">Cancelled on: {{ formatCancelledAt(bill.cancelled_at) }}</p>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <User class="h-3.5 w-3.5 text-primary" />
                        <span>Supplier Details</span>
                    </div>
                    <div class="text-sm font-semibold text-text-strong">{{ bill.supplier?.name ?? '-' }}</div>
                    <div v-if="supplierPan" class="mt-1 text-xs text-text-muted">
                        <span class="font-medium">PAN / VAT:</span> <span class="font-mono text-text-base">{{ supplierPan }}</span>
                    </div>
                </div>

                <div class="rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 flex items-center gap-1.5 text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <FileText class="h-3.5 w-3.5 text-primary" />
                        <span>Bill Metadata</span>
                    </div>
                    <div class="grid grid-cols-2 gap-y-1 text-xs">
                        <span class="text-text-muted">Supplier bill no.:</span>
                        <span class="break-all text-text-base">{{ bill.bill_number ?? '-' }}</span>

                        <span class="text-text-muted">Voucher #:</span>
                        <span class="text-text-base">{{ voucherNumber ?? '-' }}</span>

                        <template v-if="bill.project">
                            <span class="text-text-muted">Project:</span>
                            <span class="text-text-base">{{ bill.project.code ? `${bill.project.code} - ` : '' }}{{ bill.project.name }}</span>
                        </template>
                    </div>
                </div>
            </div>

            <div class="overflow-x-auto rounded border border-border-soft">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-border bg-bg-muted text-[11px] font-bold tracking-wider text-text-muted uppercase">
                        <tr>
                            <th class="w-10 px-3 py-2 text-center">S.N.</th>
                            <th class="px-3 py-2">Account</th>
                            <th class="px-3 py-2">Description</th>
                            <th class="w-20 px-3 py-2 text-center">VAT</th>
                            <th class="w-32 px-3 py-2 text-right">Amount (Rs.)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft bg-bg-surface">
                        <tr v-if="lines.length === 0">
                            <td colspan="5" class="px-3 py-4 text-center text-text-muted">No lines</td>
                        </tr>
                        <tr v-for="(line, index) in lines" :key="line.id ?? index">
                            <td class="px-3 py-2 text-center text-text-muted">{{ index + 1 }}</td>
                            <td class="px-3 py-2 font-semibold text-text-strong">
                                {{ line.account ? `${line.account.code ? `${line.account.code} - ` : ''}${line.account.name}` : '-' }}
                            </td>
                            <td class="px-3 py-2 text-text-muted">
                                <div>{{ line.narration || '-' }}</div>
                                <div v-if="line.fixed_asset_id && !isCancelled" class="text-[11px] text-text-faint">Added to the fixed asset register</div>
                            </td>
                            <td class="px-3 py-2 text-center">
                                <span :class="['inline-block px-1.5 py-0.5 text-[10px] font-semibold', line.vatable ? 'bg-primary-tint text-primary' : 'bg-bg-muted text-text-muted']">
                                    {{ line.vatable ? 'VAT' : 'Exempt' }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right font-semibold text-text-strong [font-variant-numeric:tabular-nums]">{{ formatMoney(line.amount) }}</td>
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
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-text-muted">Payment Mode:</span>
                                <span class="font-semibold text-text-strong">{{ paymentModeLabels[bill.payment_mode] ?? bill.payment_mode }}</span>
                            </div>
                            <div v-if="nonZero(bill.cash_amount)" class="flex items-center justify-between gap-2">
                                <span class="text-text-muted">Cash Paid:</span>
                                <span class="font-mono">Rs. {{ formatMoney(bill.cash_amount) }}</span>
                            </div>
                            <div v-if="nonZero(bill.bank_amount)" class="flex items-center justify-between gap-2">
                                <span class="text-text-muted">Bank Paid:</span>
                                <span class="font-mono">Rs. {{ formatMoney(bill.bank_amount) }}</span>
                            </div>
                            <div v-if="usesBank && bill.bank_account_id" class="flex items-center justify-between gap-2">
                                <span class="text-text-muted">Bank Account:</span>
                                <span>{{ accountName(bill.bank_account_id) ?? '-' }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-2 font-semibold">
                                <span class="text-text-muted">Outstanding:</span>
                                <span class="font-mono text-text-strong">Rs. {{ formatMoney(bill.outstanding_amount ?? '0.00') }}</span>
                            </div>
                        </div>

                        <div v-if="settlements.length || settledInOtherBranches" class="mt-3 border-t border-border pt-2">
                            <div class="mb-1 text-[11px] font-bold tracking-wider text-text-muted uppercase">Payments made</div>
                            <ul class="flex flex-col gap-2 text-xs">
                                <li v-for="settlement in settlements" :key="settlement.id">
                                    <div class="flex items-start justify-between gap-2">
                                        <span>
                                            {{ formatBsDate(settlement.date) || '-' }} · {{ paymentModeLabels[settlement.payment_mode] ?? settlement.payment_mode }}
                                            <template v-if="accountName(settlement.bank_account_id)"> ({{ accountName(settlement.bank_account_id) }})</template>
                                        </span>
                                        <span :class="['font-mono', settlement.status === 'cancelled' ? 'text-text-faint line-through' : 'text-text-strong']">Rs. {{ formatMoney(settlement.amount) }}</span>
                                    </div>
                                    <div v-if="settlement.reference_number" class="text-[11px] text-text-faint">Ref: {{ settlement.reference_number }}</div>
                                    <div v-if="settlement.narration" class="text-[11px] break-words text-text-faint">{{ settlement.narration }}</div>
                                    <div v-if="settlement.status === 'cancelled'" class="text-[11px] break-words text-danger">
                                        Cancelled<template v-if="settlement.cancel_reason">: {{ settlement.cancel_reason }}</template>
                                    </div>
                                </li>
                                <li v-if="settledInOtherBranches" class="flex items-center justify-between gap-2 text-text-muted">
                                    <span>Paid from other {{ plural('lower') }}</span>
                                    <span class="font-mono">Rs. {{ formatMoney(settledInOtherBranches) }}</span>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div v-if="bill.narration" class="rounded border border-border-soft bg-bg-subtle p-3">
                        <div class="mb-1 text-[11px] font-bold tracking-wider text-text-muted uppercase">Narration</div>
                        <p class="text-xs break-words">{{ bill.narration }}</p>
                    </div>
                </div>

                <div class="self-start rounded border border-border-soft bg-bg-subtle p-3">
                    <div class="mb-2 text-[11px] font-bold tracking-wider text-text-muted uppercase">Bill Summary</div>
                    <div class="flex flex-col gap-1.5 text-xs text-text-muted">
                        <!-- Line amounts are stored net of the bill discount. -->
                        <div v-if="nonZero(bill.discount_amount)" class="flex items-center justify-between gap-2">
                            <span>
                                Discount<template v-if="bill.discount_type === 'percentage'"> ({{ formatMoney(bill.discount) }}%)</template>, already deducted from lines:
                            </span>
                            <span class="font-mono text-danger">Rs. {{ formatMoney(bill.discount_amount) }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.taxable_amount ?? '0.00') }}</span>
                        </div>
                        <div v-if="nonZero(bill.nontaxable_amount)" class="flex items-center justify-between">
                            <span>Non-Taxable Amount:</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.nontaxable_amount) }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>VAT ({{ formatRate(bill.vat_rate ?? '0') }}%):</span>
                            <span class="font-mono text-text-base">Rs. {{ formatMoney(bill.vat_amount ?? '0.00') }}</span>
                        </div>
                        <div v-if="nonZero(bill.round_off)" class="flex items-center justify-between">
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
                        v-if="bill && can('capital_purchases.print')"
                        variant="secondary"
                        tone="neutral"
                        as="a"
                        :href="`/capital-purchases/${bill.id}/print`"
                        target="_blank"
                        rel="noopener"
                    >
                        <Printer class="size-4" />
                        Print Bill
                    </Button>
                </div>
                <Button variant="secondary" tone="neutral" type="button" @click="emit('close')">Close</Button>
            </div>
        </template>
    </Modal>
</template>
