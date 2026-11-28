import { computed, nextTick, ref, watch } from 'vue';

/**
 * Server `lines.N.*` errors index the payload, so they only stay correct while
 * the rows already in the payload keep their positions. Appending a row at the
 * end (or an extra row becoming complete after the last one) shifts nothing;
 * removing a row, completing/clearing one in the middle, or swapping the sale
 * does, and the stale errors are dropped then.
 *
 * @param {object} form The Inertia form (errors, clearErrors).
 * @param {() => Array<string|number>} getKeys The payload rows' identity, in payload order.
 */
export function clearLineErrorsWhenRowsShift(form, getKeys) {
    watch(
        () => getKeys().map((key) => `${key},`).join(''),
        (next, previous) => {
            if (next.startsWith(previous)) {
                return;
            }

            const stale = Object.keys(form.errors).filter((key) => key.startsWith('lines.'));

            if (stale.length > 0) {
                form.clearErrors(...stale);
            }
        },
    );
}

const LINKED_LINE_ERROR_FIELDS = ['sale_line_id', 'quantity', 'bonus_quantity'];

/**
 * Server-error plumbing of the linked sales return form: the per-row error
 * map, and scrolling the first refusal into view after a failed post.
 *
 * `bannerEl` / `formEl` are template refs: bind them with `ref="bannerEl"` and
 * `ref="formEl"` in the page that calls this.
 */
export function useSaleReturnServerErrors(form, payloadLines) {
    const bannerEl = ref(null);
    const formEl = ref(null);

    /**
     * Server errors per sale line, for the linked rows. The payload leaves out
     * rows with a blank quantity, and the server `lines.N.*` keys index that
     * filtered payload, so N is mapped back to the row through its sale_line_id.
     */
    const linkedLineErrors = computed(() => {
        const rows = {};

        payloadLines.value.forEach((line, index) => {
            const messages = [...new Set(LINKED_LINE_ERROR_FIELDS.map((field) => form.errors[`lines.${index}.${field}`]).filter(Boolean))];

            if (messages.length > 0) {
                rows[line.sale_line_id] = messages;
            }
        });

        return rows;
    });

    clearLineErrorsWhenRowsShift(form, () => payloadLines.value.map((line) => line.sale_line_id));

    /**
     * The error banners sit at the top and the post keeps the scroll position,
     * so after a refusal bring the banner into view, or failing that the first
     * server error anywhere in the form (header, refund or a per-line message,
     * all marked data-server-error), or failing that any alert. Runs on every
     * refused post, even one repeating the previous message, which a watch on
     * the error text alone would miss. Focus is left where it is.
     */
    function revealServerError() {
        nextTick(() => {
            const target = bannerEl.value?.children.length
                ? bannerEl.value
                : formEl.value?.querySelector('[data-server-error]') ?? formEl.value?.querySelector('[role="alert"]');
            const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

            target?.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
        });
    }

    return { bannerEl, formEl, linkedLineErrors, revealServerError };
}
