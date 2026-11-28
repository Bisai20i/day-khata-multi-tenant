import { computed, reactive } from 'vue';
import { calculateDocument } from '@/lib/money';
import { clearLineErrorsWhenRowsShift } from '@/composables/useSaleReturnServerErrors';

/** A line needs an item, a quantity and a rate; anything less is dropped from the payload and the preview. */
export function isUnlinkedLineComplete(line) {
    return !!line.item_id && String(line.quantity ?? '').trim() !== '' && String(line.rate ?? '').trim() !== '';
}

/** What an incomplete line is still missing, for its row-level hint. */
export function missingUnlinkedLineParts(line) {
    const missing = [];

    if (!line.item_id) {
        missing.push('an item');
    }

    if (String(line.quantity ?? '').trim() === '') {
        missing.push('a quantity');
    }

    if (String(line.rate ?? '').trim() === '') {
        missing.push('a rate');
    }

    return missing;
}

const LINE_ERROR_FIELDS = ['item_id', 'item_unit_id', 'quantity', 'bonus_quantity', 'rate'];

/**
 * State and totals of the "return without a bill" form: free-typed lines that
 * name an item and a rate, priced the way a fresh sale would be.
 */
export function useSaleReturnCreateUnlinked(props, form) {
    function blankUnlinkedLine() {
        return { item_id: null, item_unit_id: null, quantity: '', bonus_quantity: '', rate: '' };
    }

    // Lines only enter through the form's "Add item" staging row, so the list
    // starts empty rather than with a blank row.
    const unlinkedLines = reactive([]);

    const itemOptions = computed(() => props.items.map((item) => ({ value: item.id, label: item.name })));
    // A customer who is also a supplier (combined party) is tagged "Both".
    const customerOptions = computed(() =>
        props.customers.map((customer) => ({
            value: customer.id,
            label: customer.name,
            meta: customer.is_combined ? 'Both' : undefined,
            metaClass: customer.is_combined ? 'text-primary' : undefined,
        })),
    );

    function itemById(itemId) {
        return props.items.find((item) => item.id === itemId) ?? null;
    }

    // Base unit first (null = the item's own unit), then its alternate units;
    // empty when the item has no alternate unit, so the form shows plain text.
    function unitOptionsFor(line) {
        const item = itemById(line.item_id);

        if (!item || (item.units ?? []).length === 0) {
            return [];
        }

        return [{ value: null, label: item.unit }, ...item.units.map((unit) => ({ value: unit.id, label: unit.name }))];
    }

    function unitLabelFor(line) {
        return itemById(line.item_id)?.unit ?? '-';
    }

    /**
     * The line's unit conversion factor, as a string for the calculator: the
     * chosen unit's own factor, or 1 when the line is entered in the item's base
     * unit. Never parsed through `Number()` (C8).
     */
    function conversionFactorFor(line) {
        const item = itemById(line.item_id);
        const unit = (item?.units ?? []).find((candidate) => candidate.id === line.item_unit_id);

        return unit ? String(unit.conversion_factor) : '1';
    }

    function addUnlinkedLine(line = {}) {
        unlinkedLines.push({ ...blankUnlinkedLine(), ...line });
    }

    function removeUnlinkedLine(index) {
        unlinkedLines.splice(index, 1);
    }

    // Picking an item resets the unit (the old unit belongs to the old item) and
    // takes the rate the new item is normally sold at (the old rate belonged to
    // the old item), the way Sales/Create.vue's own item picker does.
    function onUnlinkedItemPicked(line, itemId) {
        line.item_id = itemId;
        line.item_unit_id = null;

        const item = itemById(itemId);

        if (item) {
            line.rate = String(item.sale_rate ?? '');
        }
    }

    // Positions (in `unlinkedLines`) of the lines that make it into the payload,
    // in payload order: the server's `lines.N.*` errors index the payload, so N
    // maps back to the N-th entry here.
    const completeLineIndexes = computed(() =>
        unlinkedLines.reduce((indexes, line, index) => (isUnlinkedLineComplete(line) ? [...indexes, index] : indexes), []),
    );
    const incompleteLineCount = computed(() => unlinkedLines.length - completeLineIndexes.value.length);
    const hasIncompleteLine = computed(() => incompleteLineCount.value > 0);

    /** Server errors per row of `unlinkedLines` (an array of message arrays, same order). */
    const unlinkedLineErrors = computed(() =>
        unlinkedLines.map((line, index) => {
            const payloadIndex = completeLineIndexes.value.indexOf(index);

            if (payloadIndex === -1) {
                return [];
            }

            return [...new Set(LINE_ERROR_FIELDS.map((field) => form.errors[`lines.${payloadIndex}.${field}`]).filter(Boolean))];
        }),
    );

    // Payload positions shift when a row is removed or one in the middle is
    // completed/cleared, which would leave a stale `lines.N.*` error pointing at
    // the wrong row. Appending at the end shifts nothing, so it keeps them.
    clearLineErrorsWhenRowsShift(form, () => completeLineIndexes.value);

    const unlinkedPayloadLines = computed(() =>
        unlinkedLines
            .filter(isUnlinkedLineComplete)
            .map((line) => ({
                item_id: line.item_id,
                item_unit_id: line.item_unit_id ?? null,
                quantity: String(line.quantity).trim(),
                bonus_quantity: String(line.bonus_quantity ?? '').trim() === '' ? '0' : String(line.bonus_quantity).trim(),
                rate: String(line.rate).trim(),
                vatable: !!itemById(line.item_id)?.is_vatable,
                conversion_factor: conversionFactorFor(line),
            })),
    );

    /**
     * The unlinked preview, computed by the very same algorithm the server runs
     * (C3/C8): `calculateDocument` with the company VAT rate and no header
     * discount or TDS, which is exactly what SalesReturn::postUnlinked() asks
     * DocumentCalculator for. `{ error }` when the entered numbers cannot make a
     * document at all.
     */
    const unlinkedTotals = computed(() => {
        if (unlinkedPayloadLines.value.length === 0) {
            return null;
        }

        const result = calculateDocument(
            unlinkedPayloadLines.value.map((line) => ({
                quantity: line.quantity,
                rate: line.rate,
                vatable: line.vatable,
                conversion_factor: line.conversion_factor,
            })),
            // A non-taxable (PAN) return forces every line non-vatable, so VAT is
            // 0 and the whole amount lands in the non-taxable total.
            { vat_rate: props.invoiceSettings.default_vat_rate, force_non_taxable: form.non_taxable === true },
        );

        return result.ok ? result.totals : { error: result.message };
    });

    // A walk-in is the usual counterparty for a return with no bill, so the
    // seeded walk-in customer is the default here (audit section 3 "Sales").
    if (props.mode === 'unlinked' && props.walkInCustomerId) {
        form.customer_id = props.walkInCustomerId;
    }

    return {
        unlinkedLines,
        itemOptions,
        customerOptions,
        unitOptionsFor,
        unitLabelFor,
        addUnlinkedLine,
        removeUnlinkedLine,
        onUnlinkedItemPicked,
        unlinkedPayloadLines,
        unlinkedTotals,
        hasIncompleteLine,
        incompleteLineCount,
        unlinkedLineErrors,
    };
}
