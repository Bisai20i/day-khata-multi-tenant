const FOCUSABLE = 'input:not([type="hidden"]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled]):not([readonly])';

/**
 * Keydown.enter handler for a bill <form>: Enter inside an <input> moves focus
 * to the next field instead of posting the form (bills are saved only with the
 * Save button). Skips events a child already handled (staging row, line
 * fields, a combobox with a highlighted option) and leaves textareas, selects
 * and buttons alone so a newline / button press still works.
 *
 * @param {KeyboardEvent} event
 */
export function advanceFocusOnEnter(event) {
    const target = event.target;

    if (event.defaultPrevented || event.isComposing || !(target instanceof HTMLInputElement)) {
        return;
    }

    event.preventDefault();

    const scope = target.form ?? target.closest('form');
    if (!scope) {
        return;
    }

    const fields = Array.from(scope.querySelectorAll(FOCUSABLE)).filter(
        (el) => el.tabIndex !== -1 && el.getClientRects().length > 0,
    );
    const next = fields[fields.indexOf(target) + 1];

    if (next) {
        next.focus();
        if (next instanceof HTMLInputElement && typeof next.select === 'function' && ['text', 'number', 'search', 'tel', 'email'].includes(next.type)) {
            next.select();
        }
    }
}
