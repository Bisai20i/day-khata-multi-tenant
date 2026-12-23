<script setup>
// Shared body of the Sales Ledger and Purchase Ledger pages: one row per bill
// with its item lines stacked inside, as in the client's old system. The two
// backends return the same payload shape; only the wording, the party query
// key, the number columns and the document link differ (see `ledger`).
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { FileSpreadsheet, FileText } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import PaginatorNav from '@/components/ui/PaginatorNav.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Button from '@/components/ui/Button.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney, formatQuantity, formatRate } from '@/lib/money';
import { formatBsDate } from '@/lib/format';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchReportFilter } from '@/composables/useBranchReportFilter';
import { useBranchLabel } from '@/composables/useBranchLabel';
import BranchReportFilter from '@/components/branch/BranchReportFilter.vue';
import BranchReportNotes from '@/components/branch/BranchReportNotes.vue';

const props = defineProps({
    ledger: { type: String, required: true, validator: (value) => ['sales-ledger', 'purchase-ledger'].includes(value) },
    bills: { type: Object, required: true },
    totals: { type: Object, required: true },
    parties: { type: Array, default: () => [] },
    stores: { type: Array, default: () => [] },
    from: { type: String, required: true },
    to: { type: String, required: true },
    partyId: { type: [Number, null], default: null },
    storeId: { type: [Number, null], default: null },
    paymentMode: { type: [String, null], default: null },
    perPage: { type: Number, default: 20 },
    // Branch filter; null when the company has no branches.
    branchReport: { type: [Object, null], default: null },
});

const WORDING = {
    'sales-ledger': {
        title: 'Sales Ledger',
        description: 'Every sales bill in the period with all of its items, rates, VAT and discount.',
        party: 'Customer',
        allParties: 'All customers',
        partyKey: 'customer_id',
        partyHeading: "Buyer's Name",
        exportPermission: 'sales_reports.export',
        returnRegister: 'Sales Return Register',
        returnRegisterUrl: '/reports/sales-return-register',
    },
    'purchase-ledger': {
        title: 'Purchase Ledger',
        description: 'Every purchase bill in the period with all of its items, rates, VAT and discount.',
        party: 'Supplier',
        allParties: 'All suppliers',
        partyKey: 'supplier_id',
        partyHeading: "Supplier's Name",
        exportPermission: 'purchase_reports.export',
        returnRegister: 'Purchase Return Register',
        returnRegisterUrl: '/reports/purchase-return-register',
    },
};

const words = computed(() => WORDING[props.ledger]);
const isSales = computed(() => props.ledger === 'sales-ledger');
const { can } = usePermissions();

// AppLayout already toasts from/to errors; the other filters are shown here.
const page = usePage();
const filterErrors = computed(() =>
    [words.value.partyKey, 'store_id', 'payment_mode', 'per_page', 'page'].map((key) => page.props.errors?.[key]).filter(Boolean),
);

const fromInput = ref(props.from);
const toInput = ref(props.to);
const partyInput = ref(props.partyId);
const storeInput = ref(props.storeId);
const paymentModeInput = ref(props.paymentMode);
const perPageInput = ref(props.perPage);

// The inputs follow whatever the server actually applied. The watch covers
// page links and the back button; applyFilter() also calls this itself, since
// a value the server dropped may leave every prop as it already was.
function syncInputs() {
    fromInput.value = props.from;
    toInput.value = props.to;
    partyInput.value = props.partyId;
    storeInput.value = props.storeId;
    paymentModeInput.value = props.paymentMode;
    perPageInput.value = props.perPage;
}

watch(() => [props.from, props.to, props.partyId, props.storeId, props.paymentMode, props.perPage], syncInputs);

const branchFilter = useBranchReportFilter(() => props.branchReport);
const { label: branchWord } = useBranchLabel();

const withAll = (label, list) => [{ value: null, label }, ...list.map((entry) => ({ value: entry.id, label: entry.name }))];
const partyOptions = computed(() => withAll(words.value.allParties, props.parties));
const storeOptions = computed(() => withAll('All stores', props.stores));
const paymentModeOptions = [
    { value: null, label: 'All payment modes' },
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
    { value: 'partial', label: 'Partial' },
    { value: 'credit', label: 'Credit' },
];
const perPageOptions = [20, 40, 80, 100].map((size) => ({ value: size, label: String(size) }));

const isLoading = ref(false);

const hasActiveFilter = computed(() => props.partyId !== null || props.storeId !== null || props.paymentMode !== null);

// No `page` here: any change of filter or page size starts again at page 1.
function applyFilter() {
    router.get(
        window.location.pathname,
        {
            from: fromInput.value,
            to: toInput.value,
            [words.value.partyKey]: partyInput.value ?? undefined,
            store_id: storeInput.value ?? undefined,
            payment_mode: paymentModeInput.value ?? undefined,
            per_page: perPageInput.value,
            ...branchFilter.toQuery(),
        },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (isLoading.value = true),
            onSuccess: syncInputs,
            onError: syncInputs,
            onFinish: () => (isLoading.value = false),
        },
    );
}

function resetFilters() {
    partyInput.value = null;
    storeInput.value = null;
    paymentModeInput.value = null;
    applyFilter();
}

function changePerPage(size) {
    perPageInput.value = size;
    applyFilter();
}

// Built from the applied props (never the unapplied inputs) so the file matches
// what is on screen. A download covers the whole range, so no page or per_page.
const exportQuery = computed(() => {
    const params = new URLSearchParams({ from: props.from, to: props.to });
    if (props.partyId !== null) {
        params.set(words.value.partyKey, String(props.partyId));
    }
    if (props.storeId !== null) {
        params.set('store_id', String(props.storeId));
    }
    if (props.paymentMode !== null) {
        params.set('payment_mode', props.paymentMode);
    }

    return branchFilter.appendTo(params).toString();
});
const downloadUrl = (format) => `/reports/${props.ledger}/${format}?${exportQuery.value}`;

// BS first, AD beside it - the same order every printed document uses.
const rangeLabel = computed(
    () => `BS ${formatBsDate(props.from)} to ${formatBsDate(props.to)} (AD ${props.from} to ${props.to})`,
);

// A bill with no lines still gets one row, so it is never silently dropped.
const linesOf = (bill) => (bill.lines.length > 0 ? bill.lines : [null]);

function quantityLabel(line) {
    const quantity = `${formatQuantity(line.quantity)} ${line.unit ?? ''}`.trim();
    const bonus = formatQuantity(line.bonus_quantity ?? '0');

    return bonus === '0' ? quantity : `${quantity} + ${bonus} free`;
}

const headCell = 'border-b-[1.5px] border-border px-[9px] py-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase';
const cell = 'px-[9px] py-1.5 align-top';
// The border sits on a bill's first row only, so lines of one bill run together.
const billBorder = (lineIndex) => (lineIndex === 0 ? 'border-t border-border' : '');
</script>

<template>
    <div>
        <PageHeader :title="words.title" :description="words.description">
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                :id-prefix="ledger"
                hide-label
                @change="applyFilter"
            />
            <template v-if="can(words.exportPermission)">
                <Button as="a" :href="downloadUrl('export')" variant="secondary" tone="purple">
                    <FileSpreadsheet class="h-[14px] w-[14px]" aria-hidden="true" />
                    Export to Excel
                </Button>
                <Button as="a" :href="downloadUrl('csv')" variant="secondary" tone="purple">
                    <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                    CSV
                </Button>
                <Button as="a" :href="downloadUrl('pdf')" target="_blank" rel="noopener" variant="secondary" tone="purple">
                    <FileText class="h-[14px] w-[14px]" aria-hidden="true" />
                    Print / PDF
                </Button>
            </template>
        </PageHeader>

        <p class="mb-4 text-[12.5px] text-text-muted">Showing report for {{ rangeLabel }}</p>

        <div
            v-if="filterErrors.length"
            class="mb-4 border-[1.5px] border-red-600 bg-red-50 px-4 py-2 text-[13px] font-semibold text-red-700"
            role="alert"
        >
            <p v-for="message in filterErrors" :key="message">{{ message }}</p>
        </div>

        <Card variant="panel" class="mb-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <Label class="mb-1">From date (BS)</Label>
                    <NepaliDateInput v-model="fromInput" />
                </div>
                <div>
                    <Label class="mb-1">To date (BS)</Label>
                    <NepaliDateInput v-model="toInput" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">{{ words.party }}</Label>
                    <Select v-model="partyInput" :options="partyOptions" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Store</Label>
                    <Select v-model="storeInput" :options="storeOptions" />
                </div>
                <div class="w-48">
                    <Label class="mb-1">Payment mode</Label>
                    <Select v-model="paymentModeInput" :options="paymentModeOptions" />
                </div>
                <Button variant="primary" tone="purple" :loading="isLoading" @click="applyFilter">Generate report</Button>
                <Button v-if="hasActiveFilter" variant="secondary" tone="purple" :disabled="isLoading" @click="resetFilters">Reset</Button>
            </div>
            <BranchReportNotes v-if="branchReport" :report="branchReport" hide-label />
        </Card>

        <Card variant="panel">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2 text-xs text-text-muted">
                    <span>Show</span>
                    <div class="w-20">
                        <Select :model-value="perPageInput" :options="perPageOptions" @update:model-value="changePerPage" />
                    </div>
                    <span>records</span>
                </div>
                <p v-if="bills.data.length > 0" class="text-xs text-text-muted" aria-live="polite">
                    Showing {{ bills.from }}-{{ bills.to }} of {{ bills.total }}
                </p>
            </div>

            <p v-if="bills.data.length === 0" class="px-1 py-6 text-center text-[13px] text-text-muted">
                No records for this period or filter. Try widening the date range.
            </p>

            <div v-else class="w-full overflow-x-auto">
                <table class="w-full border-collapse text-[12.5px] text-text-base">
                    <thead>
                        <tr>
                            <th :class="[headCell, 'text-left']">Date (BS)</th>
                            <th :class="[headCell, 'text-left']">S.N.</th>
                            <th v-if="isSales" :class="[headCell, 'text-left']">Bill No</th>
                            <template v-else>
                                <th :class="[headCell, 'text-left']">Voucher No</th>
                                <th :class="[headCell, 'text-left']">Party Invoice No</th>
                            </template>
                            <th v-if="branchReport" :class="[headCell, 'text-left']">{{ branchWord() }}</th>
                            <th :class="[headCell, 'text-left']">{{ words.partyHeading }}</th>
                            <th :class="[headCell, 'text-left']">Item</th>
                            <th :class="[headCell, 'text-right']">Qty</th>
                            <th :class="[headCell, 'text-right']">Rate</th>
                            <th :class="[headCell, 'text-right']">VAT</th>
                            <th :class="[headCell, 'text-right']">Discount</th>
                            <th :class="[headCell, 'text-right']">Total</th>
                        </tr>
                    </thead>
                    <tbody v-for="(bill, billIndex) in bills.data" :key="bill.id" :class="billIndex % 2 === 0 ? 'bg-white' : 'bg-bg-subtle'">
                        <tr v-for="(line, lineIndex) in linesOf(bill)" :key="lineIndex">
                            <template v-if="lineIndex === 0">
                                <td :rowspan="linesOf(bill).length" :class="[cell, billBorder(0), 'whitespace-nowrap']">{{ formatBsDate(bill.date) }}</td>
                                <td :rowspan="linesOf(bill).length" :class="[cell, billBorder(0)]">{{ bill.sn }}</td>
                                <td v-if="isSales" :rowspan="linesOf(bill).length" :class="[cell, billBorder(0), 'whitespace-nowrap']">
                                    <Link v-if="can('sales.view')" :href="`/sales/${bill.id}`" class="text-primary hover:underline">
                                        {{ bill.bill_number || bill.voucher_number || '-' }}
                                    </Link>
                                    <template v-else>{{ bill.bill_number || bill.voucher_number || '-' }}</template>
                                </td>
                                <template v-else>
                                    <td :rowspan="linesOf(bill).length" :class="[cell, billBorder(0), 'whitespace-nowrap']">{{ bill.voucher_number || '-' }}</td>
                                    <td :rowspan="linesOf(bill).length" :class="[cell, billBorder(0)]">{{ bill.bill_number || '-' }}</td>
                                </template>
                                <td v-if="branchReport" :rowspan="linesOf(bill).length" :class="[cell, billBorder(0)]">{{ bill.branch ?? '-' }}</td>
                                <td :rowspan="linesOf(bill).length" :class="[cell, billBorder(0)]">{{ bill.party || '-' }}</td>
                            </template>

                            <template v-if="line">
                                <td :class="[cell, billBorder(lineIndex)]">{{ line.item ?? '-' }}</td>
                                <td :class="[cell, billBorder(lineIndex), 'text-right whitespace-nowrap']">{{ quantityLabel(line) }}</td>
                                <td :class="[cell, billBorder(lineIndex), 'text-right']">{{ formatRate(line.rate) }}</td>
                                <td :class="[cell, billBorder(lineIndex), 'text-right']">{{ line.vatable ? formatMoney(line.vat_amount) : '-' }}</td>
                                <td :class="[cell, billBorder(lineIndex), 'text-right']">{{ formatMoney(line.discount_amount) }}</td>
                                <td :class="[cell, billBorder(lineIndex), 'text-right font-semibold']">{{ formatMoney(line.total) }}</td>
                            </template>
                            <template v-else>
                                <td :class="[cell, billBorder(0)]">-</td>
                                <td v-for="column in 5" :key="column" :class="[cell, billBorder(0), 'text-right']">-</td>
                            </template>
                        </tr>
                    </tbody>
                </table>
            </div>

            <PaginatorNav :paginator="bills" :label="`${words.title} pages`" />

            <div class="mt-3 flex flex-wrap items-center justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div class="font-bold text-text-strong">Total for the whole period and filters ({{ totals.count }} bills)</div>
                <div><span class="text-text-muted">VAT:</span> <span class="font-semibold">{{ formatMoney(totals.vat_amount) }}</span></div>
                <div><span class="text-text-muted">Discount:</span> <span class="font-semibold">{{ formatMoney(totals.discount_amount) }}</span></div>
                <div><span class="text-text-muted">Items total:</span> <span class="font-semibold">{{ formatMoney(totals.items_total) }}</span></div>
                <div><span class="text-text-muted">Round Off:</span> <span class="font-semibold">{{ formatMoney(totals.round_off) }}</span></div>
                <div><span class="text-text-muted">Grand total:</span> <span class="font-bold text-primary">{{ formatMoney(totals.total) }}</span></div>
            </div>

            <p class="mt-3 text-[11.5px] text-text-faint">
                Cancelled bills and returns are not included; see the
                <Link :href="words.returnRegisterUrl" class="text-primary hover:underline">{{ words.returnRegister }}</Link>
                for returns. Rate is before VAT, and discount includes each item's share of a bill-level discount.
            </p>
        </Card>
    </div>
</template>
