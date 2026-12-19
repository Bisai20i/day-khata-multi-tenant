import { onBeforeUnmount, watchEffect } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { salesEntryLabel } from '@/lib/salesEntryLabels';

/**
 * `t(english, params)` for the sales bill entry screens: Nepali while the
 * company has the Nepali sales bill switched on, the English string otherwise.
 * Display text only - never use the result as a value or compare against it.
 */
export function useSalesEntryLabels() {
    const page = usePage();

    return (text, params) => salesEntryLabel(text, !!page.props.tenant?.nepali_sales_bill, params);
}

/**
 * For the entry pages themselves: letter-spacing breaks the Devanagari
 * headline, so it is switched off (app.css) while such a page is open. The
 * class sits on <html> so that modals, rendered outside the page, are covered.
 */
export function useNepaliEntryTypography() {
    const page = usePage();
    const toggle = (on) => document.documentElement.classList.toggle('nepali-sales-entry', on);

    watchEffect(() => toggle(!!page.props.tenant?.nepali_sales_bill));
    // Before unmount, so it cannot undo the class the next entry page has just set.
    onBeforeUnmount(() => toggle(false));
}
