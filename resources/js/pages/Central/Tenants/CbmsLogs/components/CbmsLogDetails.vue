<script setup>
import { computed } from 'vue';
import Card from '@/components/ui/Card.vue';
import { formatKathmanduDateTime } from '@/lib/format';
import { displayAmount, displayText, documentTypeLabel } from './cbmsFormat';

const when = (value) => (value ? formatKathmanduDateTime(value) : '-');

const props = defineProps({
    log: { type: Object, required: true },
});

const isCreditNote = computed(() => props.log.document_type === 'billreturn');

const documentRows = computed(() => [
    { label: 'Document', value: displayText(props.log.document_label) },
    { label: 'Type', value: documentTypeLabel(props.log.document_type) },
    { label: 'Invoice number', value: displayText(props.log.invoice_number) },
    { label: 'Invoice date (BS)', value: displayText(props.log.invoice_date_bs) },
    { label: 'Seller PAN', value: displayText(props.log.seller_pan) },
    { label: 'Buyer', value: displayText(props.log.buyer_name) },
    { label: 'Buyer PAN', value: displayText(props.log.buyer_pan) },
    ...(isCreditNote.value
        ? [
              { label: 'Original invoice', value: displayText(props.log.ref_invoice_number) },
              { label: 'Credit note number', value: displayText(props.log.credit_note_number) },
              { label: 'Credit note date (BS)', value: displayText(props.log.credit_note_date_bs) },
              { label: 'Reason for return', value: displayText(props.log.reason_for_return) },
          ]
        : []),
]);

const amountRows = computed(() => [
    { label: 'Total sales', value: displayAmount(props.log.total_sales) },
    { label: 'Taxable sales (VAT)', value: displayAmount(props.log.taxable_sales_vat) },
    { label: 'VAT', value: displayAmount(props.log.vat) },
    { label: 'Tax exempted sales', value: displayAmount(props.log.tax_exempted_sales) },
    { label: 'Export sales', value: displayAmount(props.log.export_sales) },
]);

const syncRows = computed(() => [
    { label: 'Attempts', value: String(props.log.attempts ?? 0) },
    { label: 'Last IRD code', value: displayText(props.log.last_response_code) },
    { label: 'Sent at', value: when(props.log.sent_at) },
    { label: 'Last claimed', value: when(props.log.claimed_at) },
    { label: 'Last updated', value: when(props.log.updated_at) },
]);
</script>

<template>
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
        <Card variant="panel" title="Document" class="bg-bg-surface p-4 sm:p-5">
            <dl class="text-sm">
                <div v-for="row in documentRows" :key="row.label" class="flex items-start justify-between gap-3 border-b border-border-soft py-2 last:border-b-0">
                    <dt class="shrink-0 text-text-muted">{{ row.label }}</dt>
                    <dd class="min-w-0 text-right break-words text-text-strong">{{ row.value }}</dd>
                </div>
            </dl>
        </Card>

        <div class="flex min-w-0 flex-col gap-5">
            <Card variant="panel" title="Amounts (NPR)" class="bg-bg-surface p-4 sm:p-5">
                <dl class="text-sm">
                    <div v-for="row in amountRows" :key="row.label" class="flex items-start justify-between gap-3 border-b border-border-soft py-2 last:border-b-0">
                        <dt class="shrink-0 text-text-muted">{{ row.label }}</dt>
                        <dd class="min-w-0 text-right text-text-strong tabular-nums">{{ row.value }}</dd>
                    </div>
                </dl>
            </Card>

            <Card variant="panel" title="Sync history" class="bg-bg-surface p-4 sm:p-5">
                <dl class="text-sm">
                    <div v-for="row in syncRows" :key="row.label" class="flex items-start justify-between gap-3 border-b border-border-soft py-2 last:border-b-0">
                        <dt class="shrink-0 text-text-muted">{{ row.label }}</dt>
                        <dd class="min-w-0 text-right break-words text-text-strong">{{ row.value }}</dd>
                    </div>
                </dl>
            </Card>
        </div>
    </div>
</template>
