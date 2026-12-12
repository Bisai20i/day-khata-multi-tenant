/**
 * Prefill for Purchases/Create.vue in edit mode: turns the server's
 * `editingPurchase` (PurchaseController::edit()) into the form's own field
 * shape. Money, quantities and rates stay the exact decimal strings the server
 * sent; nothing here parses them as numbers.
 */

/** "5.0000" -> "5", "12.5000" -> "12.5": string trimming only, the value is unchanged. */
function trimmed(value) {
    const raw = String(value).trim();

    return raw.includes('.') ? raw.replace(/0+$/, '').replace(/\.$/, '') : raw;
}

/** A stored zero ("0", "0.00", "0.0000", "-0.00") is a blank box on the form. */
function blankWhenZero(value) {
    if (value === null || value === undefined) {
        return '';
    }

    const exact = trimmed(value);

    return /^[+-]?0*(\.0*)?$/.test(exact) ? '' : exact;
}

/** Text fields: null from the server becomes the empty string the inputs bind to. */
function text(value) {
    return value === null || value === undefined ? '' : String(value);
}

/** An exact decimal string, or the fallback when the server sent none. */
function decimal(value, fallback = '') {
    return value === null || value === undefined || value === '' ? fallback : trimmed(value);
}

/**
 * @param {object} editing the `editingPurchase` prop
 * @param {string} defaultVatRate the tenant's default VAT rate (settings.default_vat_rate)
 * @returns {object} form fields to lay over the defaults of a new bill
 */
export function purchaseEditFormData(editing, defaultVatRate) {
    return {
        supplier_id: editing.supplier_id ?? null,
        store_id: editing.store_id ?? null,
        branch_id: editing.branch_id ?? null,
        bill_number: text(editing.bill_number),
        pan_number: text(editing.pan_number),
        chalani_number: text(editing.chalani_number),
        date: text(editing.date),
        payment_mode: editing.payment_mode ?? 'credit',
        bank_account_id: editing.bank_account_id ?? null,
        discount: blankWhenZero(editing.discount),
        discount_type: editing.discount_type ?? 'flat',
        // A PAN / non-taxable bill is stored at 0% VAT, so its own rate would
        // silently post 0% if the toggle is unticked: offer the tenant default.
        vat_rate: editing.force_non_taxable === true ? decimal(defaultVatRate, '0') : decimal(editing.vat_rate, '0'),
        force_non_taxable: editing.force_non_taxable === true,
        // Only a partial bill carries a split; submit() drops them otherwise.
        cash_amount: blankWhenZero(editing.cash_amount),
        bank_amount: blankWhenZero(editing.bank_amount),
        tds_account_id: editing.tds_account_id ?? null,
        // A stored rate wins on the server, so it is the field to show when
        // there is one; otherwise the typed amount is what was withheld.
        tds_rate: blankWhenZero(editing.tds_rate),
        tds_amount: blankWhenZero(editing.tds_amount),
        round_off: blankWhenZero(editing.round_off),
        narration: text(editing.narration),
        project_id: editing.project_id ?? null,
        // Stale-form guard: sent with the PUT, checked by Purchase::amend().
        edit_count: editing.edit_count ?? 0,
        // An edit always stays in the bill's own fiscal year (the server
        // ignores any other), so the year picker is not part of edit mode.
        fiscal_year_id: null,
        reason: '',
        lines: (editing.lines ?? []).map((line) => ({
            item_id: line.item_id ?? null,
            item_unit_id: line.item_unit_id ?? null,
            quantity: decimal(line.quantity),
            bonus_quantity: blankWhenZero(line.bonus_quantity),
            rate: decimal(line.rate),
            discount: blankWhenZero(line.discount),
            discount_type: line.discount_type ?? 'flat',
            note: text(line.note),
        })),
    };
}
