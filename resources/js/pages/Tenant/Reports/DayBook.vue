<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import Card from '@/components/ui/Card.vue';
import NepaliDateInput from '@/components/ui/NepaliDateInput.vue';
import Select from '@/components/ui/Select.vue';
import Button from '@/components/ui/Button.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney, isZeroMoney } from '@/lib/money.js';
import { formatBsDate } from '@/lib/format.js';
import { usePermissions } from '@/composables/usePermissions';
import { useBranchReportFilter } from '@/composables/useBranchReportFilter';
import BranchReportFilter from '@/components/branch/BranchReportFilter.vue';
import BranchReportNotes from '@/components/branch/BranchReportNotes.vue';
import BranchBadge from '@/components/branch/BranchBadge.vue';

defineOptions({ layout: AppLayout });

const { can } = usePermissions();

const props = defineProps({
    fiscalYears: { type: Array, default: () => [] },
    fiscalYearId: { type: [Number, null], default: null },
    vouchers: { type: Array, default: () => [] },
    totalDebit: { type: String, default: '0.00' },
    totalCredit: { type: String, default: '0.00' },
    from: { type: [String, null], default: null },
    to: { type: [String, null], default: null },
    voucherType: { type: [String, null], default: null },
    voucherTypeOptions: { type: Array, default: () => [] },
    // Project selector options and the applied project (null: all projects).
    projects: { type: Array, default: () => [] },
    projectId: { type: [Number, null], default: null },
    // Branch filter; null when the company has no branches.
    branchReport: { type: [Object, null], default: null },
});

useLayoutChrome('Day Book');

const fiscalYearOptions = computed(() =>
    props.fiscalYears.map((fiscalYear) => ({
        value: fiscalYear.id,
        label: fiscalYear.status === 'open' ? `${fiscalYear.name} (open)` : fiscalYear.name,
    })),
);

const fiscalYear = ref(props.fiscalYearId);
const from = ref(props.from);
const to = ref(props.to);
const voucherType = ref(props.voucherType);
// 0 is "all projects": the select cannot hold an empty value, and the server
// reads a blank or 0 project_id as no filter.
const projectInput = ref(props.projectId ?? 0);

const projectOptions = computed(() => [
    { value: 0, label: 'All projects' },
    ...props.projects.map((project) => ({ value: project.id, label: `${project.code} - ${project.name}` })),
]);

watch(
    () => props.projectId,
    (value) => (projectInput.value = value ?? 0),
);

const branchFilter = useBranchReportFilter(() => props.branchReport);

// Kept per page rather than shared, matching this app's existing
// per-page-file convention (mem.md gotcha #5).
const voucherTypeLabels = {
    opening_balance: 'Opening Balance',
    journal: 'Journal',
    closing_entry: 'Closing Entry',
    roll_forward_adjustment: 'Roll Forward Adjustment',
    reversal: 'Reversal',
    sale: 'Sale',
    sale_abbreviated: 'Sale (Abbreviated)',
    sale_pan: 'Sale (PAN)',
    sale_amendment: 'Sale (Edited)',
    sale_return: 'Sales Return',
    purchase: 'Purchase',
    purchase_amendment: 'Purchase (Edited)',
    purchase_return: 'Purchase Return',
    capital_sale: 'Capital Sale',
    capital_purchase: 'Capital Purchase',
    fixed_asset_purchase: 'Fixed Asset Purchase',
    depreciation: 'Depreciation',
    asset_disposal: 'Asset Disposal',
    receipt: 'Receipt',
    payment: 'Payment',
    cash_receipt: 'Cash Receipt',
    cash_payment: 'Cash Payment',
    bank_receipt: 'Bank Receipt',
    bank_payment: 'Bank Payment',
    contra: 'Contra',
    material_issue: 'Material Issue',
    production: 'Production',
    production_entry: 'Production Entry',
    inventory_cost: 'Inventory Cost',
    payroll: 'Payroll',
    salary_payment: 'Salary Payment',
    staff_advance: 'Staff Advance',
    branch_stock_transfer: 'Branch Stock Transfer',
};

// See CashBook.vue: a book is only ever read inside one fiscal year.
watch(fiscalYear, (value) => {
    const chosen = props.fiscalYears.find((year) => year.id === value);
    from.value = chosen?.startDate ?? null;
    to.value = chosen?.endDate ?? null;
    applyFilter();
});

const voucherTypeFilterOptions = computed(() => [
    { value: null, label: 'All types' },
    ...props.voucherTypeOptions.map((type) => ({ value: type, label: voucherTypeLabels[type] ?? type })),
]);

function applyFilter() {
    router.get(
        window.location.pathname,
        {
            fiscal_year_id: fiscalYear.value ?? undefined,
            from: from.value ?? undefined,
            to: to.value ?? undefined,
            voucher_type: voucherType.value || undefined,
            project_id: projectInput.value || undefined,
            ...branchFilter.toQuery(),
        },
        { preserveState: true, preserveScroll: true },
    );
}

function reportUrl(path) {
    const params = new URLSearchParams({
        fiscal_year_id: fiscalYear.value ?? '',
        from: from.value ?? '',
        to: to.value ?? '',
        voucher_type: voucherType.value ?? '',
    });
    if (projectInput.value) {
        params.set('project_id', String(projectInput.value));
    }
    branchFilter.appendTo(params);
    return `${path}?${params.toString()}`;
}

const printUrl = () => reportUrl('/reports/day-book/print');
const exportUrl = () => reportUrl('/reports/day-book/export');

function voucherLabel(voucher) {
    return `${voucherTypeLabels[voucher.voucherType] ?? voucher.voucherType} #${voucher.voucherNumber}`;
}
</script>

<template>
    <div>
        <PageHeader title="Day Book" description="Every voucher posted in the period, listed by date with its debit and credit lines.">
            <BranchReportFilter
                v-if="branchReport"
                v-model:choice="branchFilter.choice.value"
                :report="branchReport"
                id-prefix="day-book"
                hide-label
                @change="applyFilter"
            />
            <template v-if="fiscalYearId !== null">
                <a v-if="can('day_book.print')" :href="printUrl()" target="_blank" rel="noopener"><Button variant="secondary" tone="purple">Print</Button></a>
                <a v-if="can('day_book.export')" :href="exportUrl()"><Button variant="secondary" tone="purple">Export</Button></a>
            </template>
        </PageHeader>

        <Card variant="panel" class="mb-4">
            <div class="flex flex-wrap items-end gap-3">
                <div class="w-56">
                    <Label class="mb-1">Fiscal year</Label>
                    <Select v-model="fiscalYear" :options="fiscalYearOptions" />
                </div>
                <div>
                    <Label class="mb-1">From date (BS)</Label>
                    <NepaliDateInput v-model="from" />
                </div>
                <div>
                    <Label class="mb-1">To date (BS)</Label>
                    <NepaliDateInput v-model="to" />
                </div>
                <div class="w-56">
                    <Label class="mb-1">Voucher type</Label>
                    <Select v-model="voucherType" :options="voucherTypeFilterOptions" />
                </div>
                <div class="w-64">
                    <Label class="mb-1">Project</Label>
                    <Select v-model="projectInput" :options="projectOptions" />
                </div>
                <Button variant="primary" tone="purple" @click="applyFilter">Generate report</Button>
            </div>
            <p v-if="from && to" class="mt-2 text-[12px] text-text-muted">
                Showing report for {{ formatBsDate(from) }} to {{ formatBsDate(to) }} BS
            </p>
            <BranchReportNotes v-if="branchReport" :report="branchReport" hide-label show-narrowed-note />
        </Card>

        <Card variant="panel">
            <p v-if="fiscalYearId === null" class="px-1 py-6 text-center text-[13px] text-text-muted">
                No fiscal year has been created yet.
            </p>

            <p v-else-if="vouchers.length === 0" class="px-1 py-6 text-center text-[13px] text-text-muted">
                No transactions in this period. Try widening the date range.
            </p>

            <div v-else class="divide-y divide-border">
                <div v-for="voucher in vouchers" :key="`${voucher.voucherType}-${voucher.voucherNumber}-${voucher.date}`" class="py-2">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 px-1 pb-1">
                        <div class="text-[13px] font-bold text-text-strong">
                            {{ formatBsDate(voucher.date) }} <span class="font-normal text-text-muted">({{ voucher.date }})</span> ·
                            {{ voucherLabel(voucher) }}
                            <BranchBadge v-if="branchReport && voucher.branch" :branch="{ name: voucher.branch }" class="ml-1 align-middle" />
                            <span v-if="voucher.party" class="font-semibold text-primary"> · {{ voucher.party }}</span>
                            <span class="font-normal text-text-muted"> · Total {{ formatMoney(voucher.total) }}</span>
                        </div>
                        <div class="text-[12.5px] text-text-muted">{{ voucher.narration ?? '-' }}</div>
                    </div>

                    <div class="flex items-center px-1 pb-1 pl-4 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">
                        <div class="flex-1">Account</div>
                        <div class="w-40 text-text-muted normal-case">Narration</div>
                        <div class="w-28 text-right">Debit (Dr)</div>
                        <div class="w-28 text-right">Credit (Cr)</div>
                    </div>

                    <div
                        v-for="(line, index) in voucher.lines"
                        :key="index"
                        class="flex items-center px-1 py-1 pl-4 text-[13px] text-text-base"
                    >
                        <div class="flex-1">{{ line.accountName }}</div>
                        <div class="w-40 truncate text-[12.5px] text-text-muted">{{ line.narration ?? '-' }}</div>
                        <div class="w-28 text-right">{{ isZeroMoney(line.debit) ? '-' : formatMoney(line.debit) }}</div>
                        <div class="w-28 text-right">{{ isZeroMoney(line.credit) ? '-' : formatMoney(line.credit) }}</div>
                    </div>
                </div>
            </div>

            <div v-if="vouchers.length > 0" class="mt-3 flex flex-wrap justify-end gap-6 border-t-[1.5px] border-border pt-3 text-[12.5px]">
                <div><span class="font-bold text-text-strong">Total Debit (Dr):</span> <span class="font-bold">{{ formatMoney(totalDebit) }}</span></div>
                <div><span class="font-bold text-text-strong">Total Credit (Cr):</span> <span class="font-bold">{{ formatMoney(totalCredit) }}</span></div>
            </div>
        </Card>
    </div>
</template>
