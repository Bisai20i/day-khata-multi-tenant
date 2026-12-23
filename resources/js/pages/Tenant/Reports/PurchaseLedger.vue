<script setup>
import AppLayout from '@/layouts/AppLayout.vue';
import { useLayoutChrome } from '@/composables/useLayoutChrome';
import BillItemLedger from '@/components/reports/BillItemLedger.vue';

defineOptions({ layout: AppLayout });

// Every prop the Purchase Ledger controller sends, declared so none of them falls
// through as an HTML attribute. The body lives in BillItemLedger.
const props = defineProps({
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

useLayoutChrome('Purchase Ledger');
</script>

<template>
    <BillItemLedger ledger="purchase-ledger" v-bind="props" />
</template>
