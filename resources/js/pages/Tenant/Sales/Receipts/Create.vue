<script setup>
import { computed, reactive, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Label from '@/components/ui/Label.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';
import { useBranchField } from '@/composables/useBranchField';
import { addMoney, compareMoney, formatMoney, isZeroMoney, parseMoney } from '@/lib/money';
import { todayInKathmandu, formatBsDate } from '@/lib/format';

const props = defineProps({
    customers: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    outstandingSales: { type: Array, default: () => [] },
    // Active projects (cost centres): { id, code, name }. Optional; the
    // chosen one tags every line of the receipt's voucher.
    projects: { type: Array, default: () => [] },
    branchOptions: { type: Array, default: () => [] },
    defaultBranchId: { type: Number, default: null },
});

const emit = defineEmits(['cancel', 'posted']);

const customerOptions = computed(() => props.customers.map((c) => ({
    value: c.id,
    label: c.name,
    // A customer whose ledger account is shared with a supplier.
    meta: c.is_combined ? 'Both' : undefined,
    metaClass: 'text-primary',
})));
const accountOptions = computed(() =>
    props.accounts.map((account) => ({
        value: account.id,
        label: account.code ? `${account.code} - ${account.name}` : account.name,
    })),
);

const projectOptions = computed(() => [
    { value: null, label: 'No project' },
    ...props.projects.map((project) => ({ value: project.id, label: project.code ? `${project.code} - ${project.name}` : project.name })),
]);

const paymentModeOptions = [
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
];

const form = useForm({
    customer_id: null,
    // Kathmandu's today, not the browser's UTC today: between midnight and
    // 05:45 Nepal time a UTC default dates the receipt a day early.
    date: todayInKathmandu(),
    amount: '',
    payment_mode: 'cash',
    bank_account_id: null,
    reference_number: '',
    project_id: null,
    narration: '',
});

const showBankAccount = computed(() => form.payment_mode === 'bank');

// Where the money came in (plan 12, BR12). Hidden, and left out of the
// payload, unless the company runs several branches and the user may pick.
const { branchId, showPicker, withBranch } = useBranchField(
    () => props.branchOptions,
    () => props.defaultBranchId,
);

// Keyed by sale id -> string allocation amount. A separate reactive map
// (not part of `form`, which only holds scalar fields) so the checklist can
// stay keyed by sale id regardless of which customer is currently selected.
const allocationAmounts = reactive({});

const customerSales = computed(() =>
    props.outstandingSales.filter((sale) => sale.customer_id === form.customer_id),
);

// Clear any stale allocations from a previously-selected customer's
// invoices when the customer changes.
watch(
    () => form.customer_id,
    () => {
        for (const key of Object.keys(allocationAmounts)) {
            delete allocationAmounts[key];
        }
    },
);

/**
 * The allocations as the server will read them: a valid, positive amount per
 * invoice. Everything is an exact 2dp string end to end - a 0.01 allocation
 * is as real as any other, and one paisa over an invoice's outstanding
 * balance is refused rather than absorbed by a tolerance (audit P0-4).
 */
const allocations = computed(() =>
    customerSales.value
        .map((sale) => ({ sale, parsed: parseMoney(allocationAmounts[sale.id] ?? '') }))
        .filter(({ parsed }) => parsed.ok && !isZeroMoney(parsed.value))
        .map(({ sale, parsed }) => ({ sale_id: sale.id, amount: parsed.value })),
);

const allocationErrors = computed(() =>
    customerSales.value
        .filter((sale) => {
            const raw = allocationAmounts[sale.id];

            if (raw === undefined || raw === null || String(raw).trim() === '') {
                return false;
            }

            const parsed = parseMoney(raw);

            return !parsed.ok || compareMoney(parsed.value, sale.outstanding) > 0 || compareMoney(parsed.value, '0.00') < 0;
        })
        .map((sale) => sale.id),
);

/**
 * A receipt cannot settle an invoice dated after it (flags G-14). Dates are
 * plain YYYY-MM-DD strings, so string order is date order. The server
 * refuses the same thing; this says so on the row before the form is sent.
 */
function isDatedAfterReceipt(sale) {
    return !!form.date && sale.date > form.date;
}

const datedAfterReceiptIds = computed(() =>
    allocations.value.filter((allocation) => {
        const sale = customerSales.value.find((candidate) => candidate.id === allocation.sale_id);
        return sale && isDatedAfterReceipt(sale);
    }).map((allocation) => allocation.sale_id),
);

/** Server field errors come back keyed by position in `allocations`; map them to the invoice row. */
const serverRowErrors = computed(() => {
    const bySaleId = {};

    for (const [key, message] of Object.entries(form.errors)) {
        const match = /^allocations\.(\d+)\./.exec(key);
        const allocation = match ? allocations.value[Number(match[1])] : null;

        if (allocation) {
            bySaleId[allocation.sale_id] = message;
        }
    }

    return bySaleId;
});

const totalAllocated = computed(() => {
    let total = '0.00';

    for (const allocation of allocations.value) {
        total = addMoney(total, allocation.amount);
    }

    return total;
});

const receiptAmount = computed(() => {
    const parsed = parseMoney(form.amount === '' ? '0' : form.amount);

    return parsed.ok ? parsed.value : null;
});

const overAllocated = computed(
    () => receiptAmount.value !== null && compareMoney(totalAllocated.value, receiptAmount.value) > 0,
);

const canSubmit = computed(
    () =>
        !form.processing
        && !!form.customer_id
        && receiptAmount.value !== null
        && compareMoney(receiptAmount.value, '0.00') > 0
        && allocationErrors.value.length === 0
        && datedAfterReceiptIds.value.length === 0
        && !overAllocated.value,
);

function submit() {
    form.transform((data) => withBranch({
        ...data,
        amount: receiptAmount.value,
        allocations: allocations.value,
    })).post('/receipts', {
        preserveScroll: true,
        onSuccess: () => emit('posted'),
    });
}
</script>

<template>
    <div>
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h3 class="text-base font-bold text-text-strong">New receipt</h3>
                <p class="mt-0.5 text-sm text-text-muted">Money received from a customer. It reduces what they owe you.</p>
            </div>
            <Button variant="secondary" tone="purple" type="button" @click="emit('cancel')">Cancel</Button>
        </div>

        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <Card variant="panel" class="grid grid-cols-3 gap-4 !p-4">
                <div>
                    <Label class="mb-1">Customer <span class="text-danger">*</span></Label>
                    <Combobox
                        :model-value="form.customer_id"
                        :options="customerOptions"
                        placeholder="Select customer"
                        @update:model-value="(v) => (form.customer_id = v)"
                    />
                    <p v-if="form.errors.customer_id" class="mt-1 text-sm text-danger">{{ form.errors.customer_id }}</p>
                </div>
                <div>
                    <Label class="mb-1">Date <span class="text-danger">*</span></Label>
                    <NepaliDateInput v-model="form.date" required />
                    <p v-if="form.errors.date" class="mt-1 text-sm text-danger">{{ form.errors.date }}</p>
                </div>
                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label>Amount <span class="text-danger">*</span></Label>
                        <InfoTip text="Total amount the customer paid." />
                    </div>
                    <Input v-model="form.amount" type="text" inputmode="decimal" placeholder="0.00" required />
                    <p v-if="form.amount !== '' && receiptAmount === null" class="mt-1 text-sm text-danger">
                        Enter an amount with at most 2 decimals.
                    </p>
                    <p v-if="form.errors.amount" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.amount }}</p>
                    <p v-if="form.errors.branch_id" class="mt-1 text-sm text-danger" role="alert">{{ form.errors.branch_id }}</p>
                </div>
                <div>
                    <Label class="mb-1">Payment mode <span class="text-danger">*</span></Label>
                    <Select
                        :model-value="form.payment_mode"
                        :options="paymentModeOptions"
                        @update:model-value="(v) => (form.payment_mode = v)"
                    />
                </div>
                <div v-if="showBankAccount">
                    <Label class="mb-1">Bank Account <span class="text-danger">*</span></Label>
                    <Combobox
                        :model-value="form.bank_account_id"
                        :options="accountOptions"
                        placeholder="Select bank account"
                        @update:model-value="(v) => (form.bank_account_id = v)"
                    />
                    <p v-if="form.errors.bank_account_id" class="mt-1 text-sm text-danger">{{ form.errors.bank_account_id }}</p>
                </div>
                <div>
                    <div class="mb-1 flex items-center gap-1">
                        <Label>Reference #</Label>
                        <InfoTip text="Cheque or transaction number, if any." />
                    </div>
                    <Input v-model="form.reference_number" type="text" placeholder="Optional" />
                </div>
                <div v-if="projects.length > 0">
                    <Label for="receipt-project" class="mb-1">Project</Label>
                    <Combobox
                        id="receipt-project"
                        :model-value="form.project_id"
                        :options="projectOptions"
                        placeholder="No project"
                        @update:model-value="(v) => (form.project_id = v)"
                    />
                    <p v-if="form.errors.project_id" class="mt-1 text-sm text-danger">{{ form.errors.project_id }}</p>
                </div>
                <div class="col-span-3">
                    <Label class="mb-1">Narration</Label>
                    <Input v-model="form.narration" type="text" placeholder="Optional" />
                </div>
            </Card>

            <Card v-if="form.customer_id" variant="panel" class="!p-4">
                <template #title>
                    <div class="flex items-center gap-1">
                        <span>Match to unpaid invoices (optional)</span>
                        <InfoTip text="Enter how much of this receipt pays off each invoice. Anything left over stays as an advance on the customer's account." />
                    </div>
                </template>
                <p v-if="!customerSales.length" class="text-sm text-text-muted">This customer has no outstanding invoices.</p>

                <div v-else class="flex flex-col gap-2">
                    <div class="grid grid-cols-[110px_1fr_110px_110px_130px] gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">
                        <span>Date</span>
                        <span>Invoice</span>
                        <span class="text-right">Total</span>
                        <span class="text-right">Outstanding</span>
                        <span>Allocate</span>
                    </div>
                    <div v-for="sale in customerSales" :key="sale.id" class="grid grid-cols-[110px_1fr_110px_110px_130px] items-center gap-2">
                        <span class="text-sm text-text-base">{{ formatBsDate(sale.date) }}</span>
                        <span class="flex min-w-0 flex-wrap items-center gap-2 text-sm text-text-base">
                            <span>{{ sale.invoice_number ?? `Sale #${sale.id}` }}</span>
                            <BranchBadge :branch-id="sale.branch_id ?? null" />
                        </span>
                        <span class="text-right text-sm text-text-base">{{ formatMoney(sale.total) }}</span>
                        <span class="text-right text-sm text-text-base">{{ formatMoney(sale.outstanding) }}</span>
                        <Input
                            :model-value="allocationAmounts[sale.id] ?? ''"
                            type="text"
                            inputmode="decimal"
                            placeholder="0.00"
                            @update:model-value="(v) => (allocationAmounts[sale.id] = v)"
                        />
                        <p
                            v-if="serverRowErrors[sale.id] || (datedAfterReceiptIds.includes(sale.id))"
                            class="col-span-5 text-xs text-danger"
                        >
                            {{ serverRowErrors[sale.id] ?? 'This invoice is dated after the receipt, so this receipt cannot settle it.' }}
                        </p>
                    </div>
                </div>

                <p v-if="allocationErrors.length" class="mt-2 text-sm text-danger">
                    An allocation is not a valid amount, or is more than that invoice still owes.
                </p>
                <p v-if="overAllocated" class="mt-2 text-sm text-danger">Allocations add up to more than the receipt amount.</p>
                <p v-if="form.errors.allocations" class="mt-2 text-sm text-danger">{{ form.errors.allocations }}</p>
            </Card>

            <Card variant="panel" class="grid grid-cols-2 gap-2 !p-4 text-sm">
                <div>
                    <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Allocated total</p>
                    <p class="font-bold text-text-strong">{{ formatMoney(totalAllocated) }}</p>
                </div>
                <div>
                    <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Receipt amount</p>
                    <p class="font-bold text-text-strong">{{ receiptAmount === null ? '-' : formatMoney(receiptAmount) }}</p>
                </div>
            </Card>

            <div class="flex items-center justify-end gap-2">
                <Button variant="secondary" tone="purple" type="button" @click="emit('cancel')">Cancel</Button>
                <Button variant="primary" tone="purple" type="submit" :disabled="!canSubmit || form.processing" :loading="form.processing">Save receipt</Button>
            </div>
        </form>
    </div>
</template>
