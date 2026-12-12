/**
 * Edit mode of Sales/Create.vue: maps the `editingSale` payload that
 * SaleController::edit() sends (the stored bill in the shape the entry form
 * submits) onto the form's field set.
 *
 * Money, quantity and rate values are exact-decimal strings and stay strings:
 * the only changes made are to the text (a zero becomes the empty box a fresh
 * form has, and the trailing zeros of a 4dp quantity/rate are dropped), never
 * arithmetic.
 */

/** '0', '0.00' or '0.0000' (and empty/null) as '', so an untouched box stays empty. */
function blankIfZero(value) {
    if (value === null || value === undefined) return '';
    const text = String(value);

    return /^[-+]?0*(\.0*)?$/.test(text) ? '' : text;
}

/** '5.0000' as '5', '12.5000' as '12.5'; a value with no decimal point is left alone. Text only. */
function trimTrailingZeros(value) {
    if (value === null || value === undefined) return '';
    const text = String(value);

    return text.includes('.') ? text.replace(/0+$/, '').replace(/\.$/, '') : text;
}

/**
 * @param {object} editing The `editingSale` prop.
 * @returns {object} The initial data of the sale form.
 */
export function saleEditFormData(editing) {
    const partial = editing.payment_mode === 'partial';

    return {
        // Not a field the cashier sees: sent back with the PUT so the server
        // can refuse a save from a form opened before someone else's edit
        // (Sale::amend()). A new bill's form data has no such key.
        edit_count: editing.edit_count,
        customer_id: editing.customer_id ?? null,
        invoice_type: editing.invoice_type,
        store_id: editing.store_id ?? null,
        chalani_number: editing.chalani_number ?? '',
        date: editing.date,
        payment_mode: editing.payment_mode ?? 'cash',
        bank_account_id: editing.bank_account_id ?? null,
        discount: blankIfZero(editing.discount),
        discount_type: editing.discount_type ?? 'flat',
        round_off: blankIfZero(editing.round_off),
        cash_amount: partial ? blankIfZero(editing.cash_amount) : '',
        bank_amount: partial ? blankIfZero(editing.bank_amount) : '',
        tds_account_id: editing.tds_account_id ?? null,
        tds_amount: blankIfZero(editing.tds_amount),
        agent_id: editing.agent_id ?? null,
        commission_amount: blankIfZero(editing.commission_amount),
        project_id: editing.project_id ?? null,
        narration: editing.narration ?? '',
        lines: (editing.lines ?? []).map((line) => ({
            item_id: line.item_id ?? null,
            item_unit_id: line.item_unit_id ?? null,
            quantity: trimTrailingZeros(line.quantity),
            bonus_quantity: blankIfZero(line.bonus_quantity) === '' ? '' : trimTrailingZeros(line.bonus_quantity),
            // Browser-only entry aid (see emptyLine()); never submitted.
            mrp: '',
            rate: trimTrailingZeros(line.rate),
            discount: blankIfZero(line.discount),
            discount_type: line.discount_type ?? 'flat',
        })),
    };
}

/**
 * Customers the edited bill may be moved to: its own customer always, and any
 * other that accepts the bill's (locked) invoice type - mirrors the server
 * check in Sale::lockedInvoiceType(), which stays the authority.
 *
 * @param {Array} customers
 * @param {object} editing
 */
export function customersForEditedSale(customers, editing) {
    if (!editing) return customers;
    const type = editing.invoice_type;

    return customers.filter((customer) => {
        if (customer.id === editing.customer_id) return true;
        const fixed = customer.invoicing_mode === 'full' || customer.invoicing_mode === 'abbreviated';

        return !((type === 'full' || type === 'abbreviated') && fixed && customer.invoicing_mode !== type);
    });
}

/**
 * Item ids on the edited bill that the form's item list does not carry. The
 * server adds the bill's own retired items to that list on edit, so this is
 * only ever an item that no longer exists at all.
 */
export function missingEditedItemIds(items, editing) {
    if (!editing) return [];
    const known = new Set(items.map((item) => item.id));

    return (editing.lines ?? []).map((line) => line.item_id).filter((id) => !known.has(id));
}
