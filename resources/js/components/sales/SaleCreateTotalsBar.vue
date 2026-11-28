<script setup>
import { computed, ref } from 'vue';
import { ChevronDown, ChevronUp, FileText } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import RoundOffField from '@/components/ui/RoundOffField.vue';
import { addMoney, formatMoney, isZeroMoney, subtractMoney } from '@/lib/money';
import { usePermissions } from '@/composables/usePermissions';

const props = defineProps({
    totals: { type: Object, default: null },
    // Round Off: v-model, only rendered while the tenant has it switched on.
    roundOff: { type: [String, Number], default: '' },
    roundOffEnabled: { type: Boolean, default: false },
    roundOffPrecision: { type: String, default: '1' },
    totalBeforeRoundOff: { type: String, default: null },
    roundOffError: { type: String, default: '' },
    showPartialFields: { type: Boolean, default: false },
    partialBalanced: { type: Boolean, default: true },
    showMoreOptions: { type: Boolean, default: false },
    canSubmit: { type: Boolean, default: false },
    processing: { type: Boolean, default: false },
    // True once the bill has a line: there is something to estimate.
    canEstimate: { type: Boolean, default: false },
    isPan: { type: Boolean, default: false },
    // Wording and actions, so a quotation can reuse this bar: the defaults are
    // the sale's, and a quotation hides Estimate / Save & Print (it saves,
    // then the list page opens its print view).
    submitLabel: { type: String, default: 'Save & post sale' },
    processingLabel: { type: String, default: 'Posting...' },
    totalLabel: { type: String, default: 'Total to pay' },
    moreOptionsLabel: { type: String, default: 'Charges & more options (store, bill discount, TDS, agent)' },
    showEstimate: { type: Boolean, default: true },
    showPrint: { type: Boolean, default: true },
    // Screen-reader hint announced while the submit button is disabled.
    cannotSubmitHint: { type: String, default: 'Choose a customer and date and add at least one item to save.' },
});

const emit = defineEmits(['update:showMoreOptions', 'update:roundOff', 'cancel', 'print', 'estimate']);

// A separate cell before Total only when Round Off actually moves the bill.
// Unreadable input (totalBeforeRoundOff null) shows nothing.
const roundOffAmount = computed(() => {
    if (!props.roundOffEnabled || !props.totals || props.totalBeforeRoundOff === null) return null;
    const amount = subtractMoney(props.totals.total, props.totalBeforeRoundOff);

    return isZeroMoney(amount) ? null : amount;
});
const signedRoundOff = computed(() =>
    roundOffAmount.value === null ? '' : (roundOffAmount.value[0] === '-' ? '' : '+') + formatMoney(roundOffAmount.value),
);

// Save & Print opens GET /sales/{sale}/print (sales.print); without the key
// the split button is hidden rather than saving and then opening a 403.
// Estimate posts to POST /sales/estimate (sales.create), hidden likewise.
const { can } = usePermissions();

// "Save & Print" copy count (audit section 4 polish, "Save & Print N
// copies"): the backend already supports ?copies=N up to
// SaleController::MAX_PRINT_COPIES (5), this just wires a picker to it.
const PRINT_COPY_OPTIONS = [1, 2, 3, 4, 5];
const printCopies = ref(1);

/** Save & Print with a specific copy count, chosen from the dropdown. */
function submitAndPrint(copies) {
    printCopies.value = copies;
    emit('print', copies);
}
</script>

<template>
    <!-- Totals + actions: pinned to the bottom of the scroll area so a
         long bill's grand total and Save buttons never scroll out of
         view (audit UX pass). -->
    <div class="sticky -bottom-4 z-10 -mx-4 -mb-4 mt-auto flex flex-col gap-3 border-t-[1.5px] border-border bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(0,0,0,.08)] sm:-bottom-6 sm:-mx-6 sm:-mb-6 sm:px-6">
        <!-- Subtotal, Discount, Taxable, Non-taxable, VAT, Total: the same
             order and the same six figures the printed bill shows, so the
             cashier can reconcile the screen against the paper line by
             line instead of having to trust that Taxable + VAT reaches the
             Total on a mixed bill. -->
        <!-- Round Off: visible without opening the More-options panel, right
             above the figures it adjusts. Only while the tenant enabled it. -->
        <div v-if="roundOffEnabled" class="flex justify-end">
            <div class="w-full sm:w-56">
                <RoundOffField
                    id="sale_round_off"
                    :model-value="roundOff"
                    :total-before-round-off="totalBeforeRoundOff"
                    :precision="roundOffPrecision"
                    :error="roundOffError"
                    @update:model-value="(v) => emit('update:roundOff', v)"
                />
            </div>
        </div>

        <div v-if="totals" class="border-[1.5px] border-border">
            <table class="w-full table-auto border-collapse text-sm">
                <thead>
                    <tr class="divide-x divide-border border-b-[1.5px] border-border bg-bg-subtle">
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Subtotal</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Discount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount on which VAT is charged">Taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount with no VAT">Non-taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Value Added Tax">VAT {{ isPan ? '(0% PAN)' : '' }}</th>
                        <th v-if="roundOffAmount !== null" class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Signed rounding adjustment">Round off</th>
                        <th class="bg-primary-tint px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-primary uppercase">{{ totalLabel }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="divide-x divide-border">
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(addMoney(totals.vatable_subtotal, totals.non_vatable_subtotal)) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.header_discount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.taxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.nontaxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.vat_amount) }}</td>
                        <td v-if="roundOffAmount !== null" class="px-3 py-1.5 font-bold text-text-strong">{{ signedRoundOff }}</td>
                        <td class="bg-primary-tint px-3 py-1.5 text-base font-extrabold text-primary">{{ formatMoney(totals.total) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="totals && showPartialFields && !partialBalanced" class="text-xs font-semibold text-danger">
            Cash + bank amounts must add up to exactly {{ formatMoney(totals.settlement_due) }}.
        </p>

        <div class="flex items-center justify-between gap-2">
            <button
                type="button"
                class="flex items-center gap-1 text-xs font-semibold text-text-muted hover:text-primary"
                @click="$emit('update:showMoreOptions', !showMoreOptions)"
            >
                <ChevronUp v-if="showMoreOptions" class="h-3.5 w-3.5" />
                <ChevronDown v-else class="h-3.5 w-3.5" />
                {{ moreOptionsLabel }}
            </button>

            <div class="flex items-center gap-2">
                <Button variant="secondary" tone="purple" type="button" @click="$emit('cancel')">Cancel</Button>
                <Button
                    v-if="showEstimate && can('sales.create')"
                    variant="secondary"
                    tone="purple"
                    type="button"
                    :disabled="!canEstimate"
                    title="Preview and print an estimate of this bill - nothing is saved"
                    @click="$emit('estimate')"
                >
                    <FileText class="h-3.5 w-3.5" /> Estimate
                </Button>
                <div v-if="showPrint && can('sales.print')" class="flex">
                    <Button
                        variant="secondary"
                        tone="purple"
                        type="button"
                        class="!rounded-r-none"
                        :disabled="!canSubmit"
                        @click="submitAndPrint(printCopies)"
                    >
                        Save &amp; Print ({{ printCopies }} {{ printCopies === 1 ? 'copy' : 'copies' }})
                    </Button>
                    <DropdownMenu align="end">
                        <template #trigger>
                            <Button variant="secondary" tone="purple" type="button" class="!rounded-l-none !border-l-0 !px-2" :disabled="!canSubmit">
                                <ChevronDown class="size-3.5" />
                            </Button>
                        </template>
                        <DropdownMenuItem v-for="n in PRINT_COPY_OPTIONS" :key="n" @select="submitAndPrint(n)">
                            {{ n }} {{ n === 1 ? 'copy' : 'copies' }}
                        </DropdownMenuItem>
                    </DropdownMenu>
                </div>
                <Button variant="primary" tone="purple" type="submit" :loading="processing" :disabled="!canSubmit">
                    {{ processing ? processingLabel : submitLabel }}
                </Button>
                <p v-if="!canSubmit && !processing" class="sr-only" role="status">
                    {{ cannotSubmitHint }}
                </p>
            </div>
        </div>
    </div>
</template>
