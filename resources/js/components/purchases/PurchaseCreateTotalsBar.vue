<script setup>
import { computed } from 'vue';
import { ChevronDown, ChevronUp } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import RoundOffField from '@/components/ui/RoundOffField.vue';
import { addMoney, formatMoney, isZeroMoney, sumMoney } from '@/lib/money';

// Same sticky bar as SaleCreateTotalsBar: the bill's figures in the order the
// printed bill shows them, the "more options" toggle and the save buttons,
// pinned to the bottom so a long bill never scrolls them out of view.
const props = defineProps({
    totals: { type: Object, default: null },
    // Round Off: v-model, an editable column only while the tenant has it on.
    roundOff: { type: [String, Number], default: '' },
    roundOffEnabled: { type: Boolean, default: false },
    roundOffPrecision: { type: String, default: '1' },
    totalBeforeRoundOff: { type: String, default: null },
    roundOffError: { type: String, default: '' },
    partialSplitError: { type: String, default: null },
    showMoreOptions: { type: Boolean, default: false },
    canSubmit: { type: Boolean, default: false },
    processing: { type: Boolean, default: false },
    // "Add another": v-model; the page keeps a blank form open after a save.
    addAnother: { type: Boolean, default: false },
    // Editing a posted bill: no "Add another", and the button says "Update".
    editing: { type: Boolean, default: false },
});

const emit = defineEmits(['update:showMoreOptions', 'update:roundOff', 'update:addAnother', 'cancel', 'print']);

// TDS never changes the bill total, only what is left to pay the supplier -
// so those two columns only appear once something is actually withheld.
const hasTds = computed(() => !!props.totals && !isZeroMoney(props.totals.tds_amount));

// Item discounts are already netted out of each line_total, so showing the
// line-total sum as "Subtotal" next to the bill discount alone hid them. The
// bar shows the gross subtotal (qty x rate) and every rupee of discount (item +
// bill), so Subtotal - Discount = Taxable + Non-taxable still holds exactly.
const lineDiscount = computed(() => (props.totals ? sumMoney(props.totals.lines.map((line) => line.discount_amount)) : '0'));
const grossSubtotal = computed(() => (props.totals ? sumMoney(props.totals.lines.map((line) => line.gross)) : '0'));
const totalDiscount = computed(() => (props.totals ? addMoney(lineDiscount.value, props.totals.header_discount) : '0'));
const discountBreakdown = computed(() =>
    props.totals ? `Item discounts ${formatMoney(lineDiscount.value)} + bill discount ${formatMoney(props.totals.header_discount)}` : '',
);
</script>

<template>
    <div class="sticky -bottom-4 z-10 -mx-4 -mb-4 mt-auto flex flex-col gap-3 border-t-[1.5px] border-border bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(0,0,0,.08)] sm:-bottom-6 sm:-mx-6 sm:-mb-6 sm:px-6">
        <div v-if="totals" class="overflow-x-auto border-[1.5px] border-border">
            <table class="w-full table-auto border-collapse whitespace-nowrap text-sm">
                <thead>
                    <tr class="divide-x divide-border border-b-[1.5px] border-border bg-bg-subtle">
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Subtotal</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Discount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount on which VAT is charged">Taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Amount with no VAT">Non-taxable amount</th>
                        <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Value Added Tax">VAT</th>
                        <th
                            v-if="roundOffEnabled"
                            class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase"
                            title="A small + or - amount that rounds the bill total. + adds to the bill, - reduces it."
                        >
                            Round off
                        </th>
                        <th
                            class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] uppercase"
                            :class="hasTds ? 'text-text-muted' : 'bg-primary-tint text-primary'"
                        >
                            Bill total
                        </th>
                        <template v-if="hasTds">
                            <th class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" title="Tax deducted at source">TDS withheld</th>
                            <th class="bg-primary-tint px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] text-primary uppercase">Payable to supplier</th>
                        </template>
                    </tr>
                </thead>
                <tbody>
                    <tr class="divide-x divide-border">
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(grossSubtotal) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong" :title="discountBreakdown">{{ formatMoney(totalDiscount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.taxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.nontaxable_amount) }}</td>
                        <td class="px-3 py-1.5 font-bold text-text-strong">{{ formatMoney(totals.vat_amount) }}</td>
                        <td v-if="roundOffEnabled" class="px-3 py-1 align-top">
                            <RoundOffField
                                id="purchase-round-off"
                                compact
                                :model-value="roundOff"
                                :total-before-round-off="totalBeforeRoundOff"
                                :precision="roundOffPrecision"
                                :error="roundOffError"
                                @update:model-value="(v) => emit('update:roundOff', v)"
                            />
                        </td>
                        <td
                            class="px-3 py-1.5"
                            :class="hasTds ? 'font-bold text-text-strong' : 'bg-primary-tint text-base font-extrabold text-primary'"
                        >
                            {{ formatMoney(totals.total) }}
                        </td>
                        <template v-if="hasTds">
                            <td class="px-3 py-1.5 font-bold text-text-strong">-{{ formatMoney(totals.tds_amount) }}</td>
                            <td class="bg-primary-tint px-3 py-1.5 text-base font-extrabold text-primary">{{ formatMoney(totals.settlement_due) }}</td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </div>
        <!-- No totals (an unreadable or out-of-range Round Off blanks them): keep
             the box on screen so it can be corrected, never unmount it mid-typing. -->
        <div v-else-if="roundOffEnabled" class="flex items-center justify-end gap-2">
            <label for="purchase-round-off" class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">Round off</label>
            <RoundOffField
                id="purchase-round-off"
                compact
                :model-value="roundOff"
                :total-before-round-off="totalBeforeRoundOff"
                :precision="roundOffPrecision"
                :error="roundOffError"
                @update:model-value="(v) => emit('update:roundOff', v)"
            />
        </div>

        <p v-if="partialSplitError" class="text-xs font-semibold text-danger">{{ partialSplitError }}</p>

        <div class="flex flex-wrap items-center justify-between gap-2">
            <button
                type="button"
                class="flex items-center gap-1 text-xs font-semibold text-text-muted hover:text-primary"
                :aria-expanded="showMoreOptions"
                @click="$emit('update:showMoreOptions', !showMoreOptions)"
            >
                <ChevronUp v-if="showMoreOptions" class="h-3.5 w-3.5" />
                <ChevronDown v-else class="h-3.5 w-3.5" />
                Charges &amp; more options (store, PAN, bill discount, VAT rate, TDS)
            </button>

            <div class="flex items-center gap-2">
                <label
                    v-if="!editing"
                    class="mr-1 flex items-center gap-2 text-[13px] text-text-base"
                    title="After saving, stay on this page with a blank form instead of going back to the list"
                >
                    <input
                        type="checkbox"
                        :checked="addAnother"
                        class="size-4 border-[1.5px] border-border"
                        @change="emit('update:addAnother', $event.target.checked)"
                    />
                    Add another
                </label>
                <Button variant="secondary" tone="purple" type="button" @click="$emit('cancel')">Cancel</Button>
                <Button variant="secondary" tone="purple" type="button" :disabled="!canSubmit || processing" @click="$emit('print')">
                    Save &amp; Print
                </Button>
                <Button variant="primary" tone="purple" type="submit" :loading="processing" :disabled="!canSubmit">
                    {{ processing ? (editing ? 'Updating...' : 'Posting...') : (editing ? 'Update purchase' : 'Save & post purchase') }}
                </Button>
                <p v-if="!canSubmit && !processing" class="sr-only" role="status">
                    Choose a supplier and date and add at least one item to save.
                </p>
            </div>
        </div>
    </div>
</template>
