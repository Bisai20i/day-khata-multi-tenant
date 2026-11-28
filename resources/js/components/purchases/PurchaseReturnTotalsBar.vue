<script setup>
import Button from '@/components/ui/Button.vue';
import { formatMoney } from '@/lib/money';

// Same sticky bar as PurchaseCreateTotalsBar / SaleCreateTotalsBar, trimmed to
// what a purchase return has: no "more options" toggle, no Save & Print, and
// figures that come from the server's quote (unlinked return) or none at all
// (linked return - the server prices it from the original bill). It is its own
// component because the shared bars always render the toggle and expect the
// full DocumentCalculator totals shape.
defineProps({
    // { taxable_amount, nontaxable_amount, vat_amount, total } as quoted by
    // GET purchase-returns/unlinked/quote, or null while there is nothing to show.
    quote: { type: Object, default: null },
    // Status line beside the buttons (what is selected, or what is being worked out).
    summary: { type: String, default: '' },
    // Cash + bank split that does not land on the total.
    splitError: { type: String, default: null },
    canSubmit: { type: Boolean, default: false },
    processing: { type: Boolean, default: false },
    // Why Save is disabled right now (read out to screen readers beside it).
    blockedHint: { type: String, default: 'Fill in the required fields and add at least one item to save.' },
    submitLabel: { type: String, default: 'Create purchase return' },
    processingLabel: { type: String, default: 'Posting...' },
});

defineEmits(['cancel']);
</script>

<template>
    <div class="sticky -bottom-4 z-10 -mx-4 -mb-4 mt-auto flex flex-col gap-3 border-t-[1.5px] border-border bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(0,0,0,.08)] sm:-bottom-6 sm:-mx-6 sm:-mb-6 sm:px-6">
        <div v-if="quote" class="overflow-x-auto border-[1.5px] border-border">
            <table class="w-full table-auto border-collapse text-sm">
                <thead>
                    <tr class="divide-x divide-border border-b-[1.5px] border-border bg-bg-subtle">
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount on which VAT is charged">Taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount with no VAT">Non-taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Value Added Tax">VAT</th>
                        <th class="bg-primary-tint px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-primary uppercase">Return total</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="divide-x divide-border">
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(quote.taxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(quote.nontaxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(quote.vat_amount) }}</td>
                        <td class="bg-primary-tint px-3 py-1.5 text-base font-extrabold text-primary">{{ formatMoney(quote.total) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="splitError" class="text-xs font-semibold text-danger" role="alert">{{ splitError }}</p>

        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs text-text-muted" aria-live="polite">{{ summary }}</p>

            <div class="flex items-center gap-2">
                <Button variant="secondary" tone="purple" type="button" @click="$emit('cancel')">Cancel</Button>
                <Button variant="primary" tone="purple" type="submit" :loading="processing" :disabled="!canSubmit">
                    {{ processing ? processingLabel : submitLabel }}
                </Button>
                <p v-if="!canSubmit && !processing" class="sr-only" role="status">
                    {{ blockedHint }}
                </p>
            </div>
        </div>
    </div>
</template>
