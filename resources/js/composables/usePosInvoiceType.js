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
 */
export function usePosInvoiceType({ props, form, cartLoadToken }) {
    const isCompanyBoth = computed(() => props.invoiceSettings?.active_invoice_type === 'both');
    const companyDefaultInvoiceType = computed(() => {
        const type = props.invoiceSettings?.active_invoice_type;
        return type && type !== 'both' ? type : 'full';
    });

    const activeInvoiceType = computed(() => (form.invoice_type && form.invoice_type !== 'both' ? form.invoice_type : companyDefaultInvoiceType.value));

    // What a cart the cashier may toggle starts on: their last manual pick,
    // else the company default.
    function preferredInvoiceType() {
        return getRememberedInvoiceType() ?? companyDefaultInvoiceType.value;
    }

    function applyInvoiceType(type) {
        form.invoice_type = type === 'both' ? companyDefaultInvoiceType.value : type;
    }

    // The cashier's own Full Tax / ABIT click: applied and remembered, so the
    // next bill starts on it. Forced and default types go through applyInvoiceType.
    function setInvoiceType(type) {
        applyInvoiceType(type);
        rememberInvoiceType(type);
    }

    const selectedCustomer = computed(() => props.customers.find((c) => c.id === form.customer_id) ?? null);

    function isTogglable(customer) {
        if (props.invoiceSettings?.active_invoice_type === 'pan') return false;
        const mode = customer?.invoicing_mode;
        return mode === 'both' || (isCompanyBoth.value && mode !== 'full' && mode !== 'abbreviated');
    }

    const canToggleInvoiceType = computed(() => isTogglable(selectedCustomer.value));

    // True while form.invoice_type was forced by the previous customer's fixed
    // mode rather than picked by the cashier, so it must not carry over to a
    // customer the cashier may toggle for.
    let forcedByCustomer = false;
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
                forcedByCustomer = false;
                return;
            }

            const mode = customer?.invoicing_mode;
            if (mode === 'full' || mode === 'abbreviated') {
                applyInvoiceType(mode);
                forcedByCustomer = true;
            } else if (isTogglable(customer)) {
                const isChoice = activeInvoiceType.value === 'full' || activeInvoiceType.value === 'abbreviated';
                if (!isChoice || (forcedByCustomer && !isCartLoad)) {
                    applyInvoiceType(preferredInvoiceType());
                }
                forcedByCustomer = false;
            } else {
                applyInvoiceType(companyDefaultInvoiceType.value);
                forcedByCustomer = false;
            }
        },
        { immediate: true },
    );

    return { activeInvoiceType, canToggleInvoiceType, setInvoiceType };
}
