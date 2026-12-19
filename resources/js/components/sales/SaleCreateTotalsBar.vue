<script setup>
import { computed, ref } from 'vue';
import { ChevronDown, ChevronUp, FileText } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import DropdownMenu from '@/components/ui/DropdownMenu.vue';
import DropdownMenuItem from '@/components/ui/DropdownMenuItem.vue';
import RoundOffField from '@/components/ui/RoundOffField.vue';
import { addMoney, formatMoney, sumMoney } from '@/lib/money';
import { usePermissions } from '@/composables/usePermissions';
import { fillLabel } from '@/lib/salesEntryLabels';

const props = defineProps({
    // Translator for the fixed wording; the sales entry screens pass theirs.
    tr: { type: Function, default: fillLabel },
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
    // "Add another": v-model, shown only where the page offers it (the sale
    // form); the page then keeps a blank form open after a save.
    showAddAnother: { type: Boolean, default: false },
    addAnother: { type: Boolean, default: false },
    // Screen-reader hint announced while the submit button is disabled.
    cannotSubmitHint: { type: String, default: 'Choose a customer and date and add at least one item to save.' },
});

const emit = defineEmits(['update:showMoreOptions', 'update:roundOff', 'update:addAnother', 'cancel', 'print', 'estimate']);

// One Discount figure for the whole bill, as the printed bill (pdf/sale.blade.php)
// shows it: every line's own discount plus the bill discount. The calculator's
// vatable/non-vatable subtotals are already net of line discounts, so Subtotal
// adds them back - Subtotal - Discount still equals Taxable + Non-taxable.
const lineDiscountTotal = computed(() => sumMoney((props.totals?.lines ?? []).map((line) => line.discount_amount)));
const totalDiscount = computed(() => (props.totals ? addMoney(props.totals.header_discount, lineDiscountTotal.value) : null));
const grossSubtotal = computed(() =>
    props.totals
        ? addMoney(addMoney(props.totals.vatable_subtotal, props.totals.non_vatable_subtotal), lineDiscountTotal.value)
        : null,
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
        <!-- Round Off: an editable column of the totals table, right before
             the Total it adjusts. Only while the tenant enabled it. -->
        <div v-if="totals" class="overflow-x-auto border-[1.5px] border-border">
            <table class="w-full table-auto border-collapse whitespace-nowrap text-sm">
                <thead>
                    <tr class="divide-x divide-border border-b-[1.5px] border-border bg-bg-subtle">
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">{{ tr('Subtotal') }}</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :title="tr('Line discounts plus the bill discount')">{{ tr('Discount') }}</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :title="tr('Amount on which VAT is charged')">{{ tr('Taxable amount') }}</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :title="tr('Amount with no VAT')">{{ tr('Non-taxable amount') }}</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :title="tr('Value Added Tax')">{{ tr('VAT') }} {{ isPan ? '(0% PAN)' : '' }}</th>
                        <th
                            v-if="roundOffEnabled"
                            class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase"
                            :title="tr('A small + or - amount that rounds the bill total. + adds to the bill, - reduces it.')"
                        >
                            {{ tr('Round off') }}
                        </th>
                        <th class="bg-primary-tint px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-primary uppercase">{{ tr(totalLabel) }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="divide-x divide-border">
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(grossSubtotal) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totalDiscount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.taxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.nontaxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.vat_amount) }}</td>
                        <td v-if="roundOffEnabled" class="px-3 py-1 align-top">
                            <RoundOffField
                                :tr="tr"
                                id="sale_round_off"
                                compact
                                :model-value="roundOff"
                                :total-before-round-off="totalBeforeRoundOff"
                                :precision="roundOffPrecision"
                                :error="roundOffError"
                                @update:model-value="(v) => emit('update:roundOff', v)"
                            />
                        </td>
                        <td class="bg-primary-tint px-3 py-1.5 text-base font-extrabold text-primary">{{ formatMoney(totals.total) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <!-- No totals (an unreadable or out-of-range Round Off blanks them): keep
             the box on screen so it can be corrected, never unmount it mid-typing. -->
        <div v-else-if="roundOffEnabled" class="flex items-center justify-end gap-2">
            <label for="sale_round_off" class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">{{ tr('Round off') }}</label>
            <RoundOffField
                :tr="tr"
                id="sale_round_off"
                compact
                :model-value="roundOff"
                :total-before-round-off="totalBeforeRoundOff"
                :precision="roundOffPrecision"
                :error="roundOffError"
                @update:model-value="(v) => emit('update:roundOff', v)"
            />
        </div>

        <p v-if="totals && showPartialFields && !partialBalanced" class="text-xs font-semibold text-danger">
            {{ tr('Cash + bank amounts must add up to exactly {amount}.', { amount: formatMoney(totals.settlement_due) }) }}
        </p>

        <div class="flex items-center justify-between gap-2">
            <button
                type="button"
                class="flex items-center gap-1 text-xs font-semibold text-text-muted hover:text-primary"
                @click="$emit('update:showMoreOptions', !showMoreOptions)"
            >
                <ChevronUp v-if="showMoreOptions" class="h-3.5 w-3.5" />
                <ChevronDown v-else class="h-3.5 w-3.5" />
                {{ tr(moreOptionsLabel) }}
            </button>

            <div class="flex items-center gap-2">
                <label
                    v-if="showAddAnother"
                    class="mr-1 flex items-center gap-2 text-[13px] text-text-base"
                    :title="tr('After saving, stay on this page with a blank form instead of going back to the list')"
                >
                    <input
                        type="checkbox"
                        :checked="addAnother"
                        class="size-4 border-[1.5px] border-border"
                        @change="emit('update:addAnother', $event.target.checked)"
                    />
                    {{ tr('Add another') }}
                </label>
                <Button variant="secondary" tone="purple" type="button" @click="$emit('cancel')">{{ tr('Cancel') }}</Button>
                <Button
                    v-if="showEstimate && can('sales.create')"
                    variant="secondary"
                    tone="purple"
                    type="button"
                    :disabled="!canEstimate"
                    :title="tr('Preview and print an estimate of this bill - nothing is saved')"
                    @click="$emit('estimate')"
                >
                    <FileText class="h-3.5 w-3.5" /> {{ tr('Estimate') }}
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
                        {{ tr('Save & Print') }} ({{ printCopies }} {{ tr(printCopies === 1 ? 'copy' : 'copies') }})
                    </Button>
                    <DropdownMenu align="end">
                        <template #trigger>
                            <Button variant="secondary" tone="purple" type="button" class="!rounded-l-none !border-l-0 !px-2" :disabled="!canSubmit">
                                <ChevronDown class="size-3.5" />
                            </Button>
                        </template>
                        <DropdownMenuItem v-for="n in PRINT_COPY_OPTIONS" :key="n" @select="submitAndPrint(n)">
                            {{ n }} {{ tr(n === 1 ? 'copy' : 'copies') }}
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
