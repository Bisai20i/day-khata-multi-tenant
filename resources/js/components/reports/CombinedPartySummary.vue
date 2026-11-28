<script setup>
import { computed } from 'vue';
import Card from '@/components/ui/Card.vue';
import { formatMoney } from '@/lib/money.js';

/**
 * Receivable/payable summary for a party that is both a customer and a supplier.
 * Every amount arrives as a 2dp decimal string; net and opening are signed (Dr minus Cr).
 */
const props = defineProps({
    summary: { type: Object, required: true },
});

// Bucket rows keep their sign (a reversal can net a bucket below zero, as in the PDF and Excel).
const amount = (value) => formatMoney(value ?? '0.00');

// Opening and net are signed Dr-minus-Cr; the side word carries the direction, so the sign is dropped.
const unsignedAmount = (value) => amount(value).replace(/^-/, '');

const openingSide = computed(() => {
    const text = formatMoney(props.summary.opening_net ?? '0.00');

    if (text === '0.00') {
        return '';
    }

    return text.startsWith('-') ? 'Payable' : 'Receivable';
});

const netLabel = computed(() => {
    if (props.summary.side === 'receivable') return 'Receivable';
    if (props.summary.side === 'payable') return 'Payable';
    return 'Settled';
});

const netClass = computed(() => {
    if (props.summary.side === 'receivable') return 'text-success';
    if (props.summary.side === 'payable') return 'text-danger';
    return 'text-text-muted';
});

const rows = computed(() => [
    { label: 'Total Receivable (Sales)', value: props.summary.total_receivable },
    { label: 'Less: Sales Returns', value: props.summary.sales_returns },
    { label: 'Total Payable (Purchases)', value: props.summary.total_payable },
    { label: 'Less: Purchase Returns', value: props.summary.purchase_returns },
    { label: 'Settlements / Adjustments (Dr)', value: props.summary.settlements_dr },
    { label: 'Settlements / Adjustments (Cr)', value: props.summary.settlements_cr },
]);
</script>

<template>
    <Card variant="panel" class="p-3">
        <h2 class="text-[13px] font-bold text-text-strong">Customer + Supplier summary</h2>

        <dl class="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="row in rows" :key="row.label" class="flex items-baseline justify-between gap-2 border-b border-border py-1">
                <dt class="text-xs text-text-muted">{{ row.label }}</dt>
                <dd class="font-mono text-xs font-semibold text-text-strong">Rs. {{ amount(row.value) }}</dd>
            </div>
            <div class="flex items-baseline justify-between gap-2 border-b border-border py-1">
                <dt class="text-xs text-text-muted">Opening</dt>
                <dd class="font-mono text-xs font-semibold text-text-strong">
                    Rs. {{ unsignedAmount(summary.opening_net) }}
                    <span v-if="openingSide" class="text-[11px] font-semibold text-text-muted">{{ openingSide }}</span>
                </dd>
            </div>
        </dl>

        <div class="mt-2 flex items-baseline justify-between gap-2 rounded border border-border bg-bg-subtle px-3 py-2">
            <span class="text-[11px] font-bold uppercase tracking-wider text-text-muted">Net Outstanding</span>
            <span class="text-base font-extrabold" :class="netClass">
                <span class="font-mono">Rs. {{ unsignedAmount(summary.net) }}</span>
                <span class="ml-1 text-xs font-bold">{{ netLabel }}</span>
            </span>
        </div>

        <p v-if="summary.footing_ok === false" class="mt-2 text-xs font-medium text-danger">
            Summary does not foot to the ledger balance - please review.
        </p>
    </Card>
</template>
