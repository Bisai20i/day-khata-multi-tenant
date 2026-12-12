const STORAGE_KEY = 'day-khata:invoice-type-preference';

/**
 * The Full Tax / ABIT type the cashier last picked by hand, so the next bill
 * starts on it instead of snapping back to Full Tax. Only 'full' and
 * 'abbreviated' are ever remembered - a customer-forced or PAN type is not a
 * cashier choice. Storage can be blocked, so every access is guarded.
 *
 * @returns {'full'|'abbreviated'|null}
 */
export function getRememberedInvoiceType() {
    try {
        const value = localStorage.getItem(STORAGE_KEY);
        return value === 'full' || value === 'abbreviated' ? value : null;
    } catch {
        return null;
    }
}

/**
 * @param {string} type Ignored unless 'full' or 'abbreviated'.
 */
export function rememberInvoiceType(type) {
    if (type !== 'full' && type !== 'abbreviated') return;
    try {
        localStorage.setItem(STORAGE_KEY, type);
    } catch {
        // Storage unavailable: the choice just isn't remembered.
    }
}
