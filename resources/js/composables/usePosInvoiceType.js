import { computed, watch } from 'vue';
import { getRememberedInvoiceType, rememberInvoiceType } from '@/lib/invoiceTypePreference';

/**
 * POS invoice type: which of Full Tax / ABIT / PAN the active cart is sold as,
 * and whether the cashier may flip between Full Tax and ABIT.
 *
 * Company-level 'both' (ABIT + Full Tax) is a setting, never a sale's own
 * type: a cart is always 'full', 'abbreviated' or 'pan'. A customer locked to
 * 'full'/'abbreviated' forces that type; the cashier only toggles when the
 * customer allows both, or the company is on 'both' and the customer has no
 * restriction of its own. A PAN company is always 'pan' with no toggle.
 *
 * @param {object} options
 * @param {{ customers: Array, invoiceSettings: object }} options.props
 * @param {object} options.form The active cart's form.
 * @param {import('vue').Ref<number>} options.cartLoadToken Bumped by usePosCarts
 *        whenever a cart is loaded into `form` (tab switch, new/closed cart,
 *        restore) - tells a cart load apart from the cashier changing customer.
 * @param {() => 'full'|'abbreviated'|null} options.pickedInvoiceType The type
 *        clicked on the active tab (usePosCarts), if any.
 * @param {(type: string|null) => void} options.setPickedInvoiceType
 */
export function usePosInvoiceType({ props, form, cartLoadToken, pickedInvoiceType, setPickedInvoiceType }) {
    const isCompanyBoth = computed(() => props.invoiceSettings?.active_invoice_type === 'both');
    const companyDefaultInvoiceType = computed(() => {
        const type = props.invoiceSettings?.active_invoice_type;
        return type && type !== 'both' ? type : 'full';
    });

    const activeInvoiceType = computed(() => (form.invoice_type && form.invoice_type !== 'both' ? form.invoice_type : companyDefaultInvoiceType.value));

    // What a cart the cashier may toggle starts on: the pick made on this tab,
    // else their last pick anywhere, else the company default.
    function preferredInvoiceType() {
        return pickedInvoiceType() ?? getRememberedInvoiceType() ?? companyDefaultInvoiceType.value;
    }

    function applyInvoiceType(type) {
        form.invoice_type = type === 'both' ? companyDefaultInvoiceType.value : type;
    }

    // The cashier's own Full Tax / ABIT click: applied, held on this tab and
    // remembered, so other bills follow it. Forced and default types go through
    // applyInvoiceType.
    function setInvoiceType(type) {
        applyInvoiceType(type);
        setPickedInvoiceType(type);
        rememberInvoiceType(type);
    }

    const selectedCustomer = computed(() => props.customers.find((c) => c.id === form.customer_id) ?? null);

    function isTogglable(customer) {
        if (props.invoiceSettings?.active_invoice_type === 'pan') return false;
        const mode = customer?.invoicing_mode;
        return mode === 'both' || (isCompanyBoth.value && mode !== 'full' && mode !== 'abbreviated');
    }

    const canToggleInvoiceType = computed(() => isTogglable(selectedCustomer.value));

    // True while form.invoice_type was set by the previous customer (a fixed
    // mode, or no choice allowed so the company default) rather than picked by
    // the cashier, so it must not carry over to a customer they may toggle for.
    let imposedByCustomer = false;
    let lastCartLoadToken = cartLoadToken.value;

    watch(
        [selectedCustomer, cartLoadToken],
        ([customer, token]) => {
            // A cart load sets customer_id and invoice_type together, so the
            // loaded type is the cart's own choice: clamp it, never reset it.
            const isCartLoad = token !== lastCartLoadToken;
            lastCartLoadToken = token;

            if (props.invoiceSettings?.active_invoice_type === 'pan') {
                applyInvoiceType('pan');
                imposedByCustomer = false;
                return;
            }

            const mode = customer?.invoicing_mode;
            if (mode === 'full' || mode === 'abbreviated') {
                applyInvoiceType(mode);
                imposedByCustomer = true;
            } else if (isTogglable(customer)) {
                const isChoice = activeInvoiceType.value === 'full' || activeInvoiceType.value === 'abbreviated';
                if (!isChoice || (imposedByCustomer && !isCartLoad)) {
                    applyInvoiceType(preferredInvoiceType());
                }
                imposedByCustomer = false;
            } else {
                applyInvoiceType(companyDefaultInvoiceType.value);
                imposedByCustomer = true;
            }
        },
        { immediate: true },
    );

    // Emptying a cart (Clear cart, or removing the last line) ends that bill: the
    // tab's pick goes with it and it follows the last pick again. A tab switch
    // changes the line count too, so a cart load is not an emptying.
    watch(
        [() => form.lines.length, cartLoadToken],
        ([count, token], [previousCount, previousToken]) => {
            if (token !== previousToken || count !== 0 || previousCount === 0) return;

            setPickedInvoiceType(null);
            const remembered = getRememberedInvoiceType();
            if (remembered && canToggleInvoiceType.value) {
                applyInvoiceType(remembered);
            }
        },
    );

    return { activeInvoiceType, canToggleInvoiceType, setInvoiceType };
}
