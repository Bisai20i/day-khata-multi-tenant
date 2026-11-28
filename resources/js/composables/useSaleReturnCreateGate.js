import { computed } from 'vue';
import { formatMoney, moneyEquals } from '@/lib/money';

/**
 * The totals bar of a sales return: its figures, whether Save is allowed, and
 * the plain-words reason when it is not. `ctx` carries the page's refs.
 */
export function useSaleReturnCreateGate(props, form, ctx) {
    const {
        isUnlinked,
        totals,
        payloadLines,
        lineErrors,
        unlinkedTotals,
        unlinkedPayloadLines,
        hasIncompleteLine,
        incompleteLineCount,
        refundSplitError,
    } = ctx;

    // The sale's signed Round Off share this return gives back: a separate cell
    // before the total only when it is not zero. It is already inside the total.
    const signedRoundOff = computed(() => {
        const amount = totals.value.roundOff;

        return moneyEquals(amount, '0.00') ? null : (amount[0] === '-' ? '' : '+') + formatMoney(amount);
    });

    // The bar's figures, formatted here from the exact-decimal totals: a linked
    // return reverses VAT and TDS (and its share of the sale's Round Off); an
    // unlinked one is priced like a fresh sale, with no TDS.
    const totalCells = computed(() => {
        if (isUnlinked.value) {
            const preview = unlinkedTotals.value;

            if (!preview || preview.error) {
                return null;
            }

            return [
                { label: 'Taxable', value: formatMoney(preview.taxable_amount) },
                { label: 'Non-taxable', value: formatMoney(preview.nontaxable_amount) },
                { label: 'VAT', value: formatMoney(preview.vat_amount) },
                { label: 'Credit note total', value: formatMoney(preview.total), total: true },
            ];
        }

        const cells = [
            { label: 'Taxable', value: formatMoney(totals.value.taxable) },
            { label: 'Non-taxable', value: formatMoney(totals.value.nontaxable) },
            { label: 'VAT reversed', value: formatMoney(totals.value.vat) },
            { label: 'TDS reversed', value: formatMoney(totals.value.tds) },
        ];

        if (signedRoundOff.value !== null) {
            cells.push({ label: 'Round off', value: signedRoundOff.value, title: "Share of the invoice's signed rounding adjustment" });
        }

        cells.push({ label: 'Credit note total', value: formatMoney(totals.value.total), total: true });

        return cells;
    });

    const canSubmit = computed(() => {
        if (form.processing || !form.date || refundSplitError.value) {
            return false;
        }

        if (isUnlinked.value) {
            return (
                !!form.customer_id &&
                !hasIncompleteLine.value &&
                unlinkedPayloadLines.value.length > 0 &&
                !!unlinkedTotals.value &&
                !unlinkedTotals.value.error
            );
        }

        return !!props.selectedSale && payloadLines.value.length > 0 && lineErrors.value.length === 0;
    });

    /** The first reason the submit button is disabled, in plain words for the totals bar. */
    const blockedReason = computed(() => {
        if (!form.date) {
            return 'Enter the return date.';
        }

        if (refundSplitError.value) {
            return 'Fix the refund amounts to post.';
        }

        if (isUnlinked.value) {
            if (!form.customer_id) {
                return 'Choose the customer being credited.';
            }

            if (hasIncompleteLine.value) {
                const count = incompleteLineCount.value;

                return `${count} ${count === 1 ? 'line is' : 'lines are'} incomplete: each needs an item, quantity and rate. Complete or remove ${count === 1 ? 'it' : 'them'} to post.`;
            }

            if (unlinkedPayloadLines.value.length === 0) {
                return 'Add at least one item to return.';
            }

            if (unlinkedTotals.value?.error) {
                return 'Fix the amounts shown in red to post.';
            }

            return '';
        }

        if (!props.selectedSale) {
            return 'Pick the original invoice first.';
        }

        if (lineErrors.value.length > 0) {
            return 'Fix the quantities shown in red to post.';
        }

        if (payloadLines.value.length === 0) {
            return 'Enter a return quantity on at least one line to post.';
        }

        return '';
    });

    return { totalCells, canSubmit, blockedReason };
}
