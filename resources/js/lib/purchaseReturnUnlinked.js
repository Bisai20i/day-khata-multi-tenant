/**
 * Pure helpers for the unlinked purchase return form
 * (components/purchases/PurchaseReturnUnlinkedForm.vue). Nothing here touches
 * component state.
 */

import { formatQuantity } from './money.js';

/** A blank line: no item, base unit, no rate (valued at average cost). */
export function blankUnlinkedLine() {
    return { item_id: null, item_unit_id: null, quantity: '', rate: '' };
}

/** A line the server should price: it names an item and a non-zero quantity. */
export function isFilledUnlinkedLine(line) {
    return !!line.item_id && line.quantity !== '' && line.quantity !== null && line.quantity !== '0';
}

/**
 * What a COMMITTED line still lacks before it can be priced and posted, or null
 * when it is complete. Same rule as isFilledUnlinkedLine; a blank rate is legal
 * (the line is valued at the item's average cost), so rate is never checked.
 *
 * @returns {?string}
 */
export function unlinkedLineHint(line) {
    if (isFilledUnlinkedLine(line)) {
        return null;
    }

    return line.item_id ? 'Enter a quantity' : 'Pick an item';
}

/**
 * How the refund can arrive. "Cash + bank" needs the exact total to split
 * against (the server refuses any split that does not land on it), and
 * "Credit to supplier" puts the refund on the supplier's account, so it needs
 * a supplier (StoreUnlinkedPurchaseReturnRequest: required_if credit).
 *
 * @param {{ canSplit: boolean, hasSupplier: boolean }} options
 * @returns {Array<{ value: string, label: string }>}
 */
export function unlinkedRefundModeOptions({ canSplit, hasSupplier }) {
    return [
        { value: 'cash', label: 'Cash' },
        { value: 'bank', label: 'Bank' },
        ...(canSplit ? [{ value: 'partial', label: 'Cash + bank' }] : []),
        ...(hasSupplier ? [{ value: 'credit', label: 'Credit to supplier' }] : []),
    ];
}

/** Only a refund that actually lands in a bank account asks for one. */
export function unlinkedModeNeedsBank(mode) {
    return mode === 'bank' || mode === 'partial';
}

/**
 * Query string for GET /purchase-returns/unlinked/quote. Quantities and rates
 * go out exactly as typed, never through Number().
 *
 * @param {{ date: string, vat_rate: string }} header
 * @param {Array<{ item_id: number, item_unit_id: ?number, quantity: string, rate: string }>} lines filled lines only
 */
export function unlinkedQuoteQuery(header, lines) {
    const params = new URLSearchParams();
    params.set('date', header.date ?? '');

    if (header.vat_rate !== '' && header.vat_rate !== null && header.vat_rate !== undefined) {
        params.set('vat_rate', header.vat_rate);
    }

    lines.forEach((line, index) => {
        params.set(`lines[${index}][item_id]`, String(line.item_id));
        if (line.item_unit_id) {
            params.set(`lines[${index}][item_unit_id]`, String(line.item_unit_id));
        }
        params.set(`lines[${index}][quantity]`, line.quantity);
        if (line.rate !== '' && line.rate !== null) {
            params.set(`lines[${index}][rate]`, line.rate);
        }
    });

    return params.toString();
}

/** Text of the base-unit choice, also the unit select's placeholder (value null). */
export function unlinkedBaseUnitLabel(item) {
    return item?.unit ? `${item.unit} (base)` : 'Base unit';
}

/**
 * Unit choices of a line: the item's base unit first (no item_unit_id, factor
 * 1), then its alternate units with their conversion factor.
 *
 * @param {?{ unit: string, units?: Array<{ id: number, name: string, conversion_factor: string }> }} item
 * @returns {Array<{ value: ?number, label: string }>}
 */
export function unlinkedUnitOptions(item) {
    if (!item) {
        return [];
    }

    return [
        { value: null, label: unlinkedBaseUnitLabel(item) },
        ...(item.units ?? []).map((unit) => ({ value: unit.id, label: `${unit.name} (x${formatQuantity(unit.conversion_factor)})` })),
    ];
}

/**
 * The first reason Save is off, in the same order the form's canSubmit checks
 * its conditions (pricing, total, reason, cash + bank split, incomplete rows),
 * so the screen-reader hint beside the disabled button always names the first
 * blocker rather than only the last one.
 *
 * @param {{
 *   quoting: boolean,
 *   hasTotal: boolean,
 *   quoteError: ?string,
 *   incompleteMessage: string,
 *   reasonFilled: boolean,
 *   splitError: ?string,
 * }} state
 * @returns {?string} null when nothing blocks Save
 */
export function unlinkedBlockedHint({ quoting, hasTotal, quoteError, incompleteMessage, reasonFilled, splitError }) {
    if (quoting) {
        return 'Working out the total...';
    }

    if (!hasTotal) {
        return incompleteMessage || quoteError || 'Add an item and a quantity to see the total.';
    }

    if (!reasonFilled) {
        return 'Enter the reason for the return to save.';
    }

    if (splitError) {
        return splitError;
    }

    return incompleteMessage || null;
}

/**
 * Bring a refused post's message into view: the banner when there is one,
 * otherwise the first visible field error (`[role="alert"]`) inside `root`.
 * Null-safe, and honours the reduced-motion preference.
 *
 * @param {?Element} banner
 * @param {?Element} root
 */
export function scrollToServerError(banner, root) {
    const target = banner ?? root?.querySelector?.('[role="alert"]') ?? null;
    const reduceMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

    target?.scrollIntoView?.({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
}
