import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Whether this tenant page may offer posting, from the props
 * HandleInertiaRequests shares. Two things stop it:
 *
 * - no open fiscal year: every posting path needs one (JournalVoucher::post());
 * - an expired subscription: the company is read-only and the server refuses
 *   every write.
 *
 * `hasOpenFiscalYear` is the combined "can post" flag that posting pages use
 * to hide their create buttons. Anything that needs to say *why* posting is off
 * must read the raw values: `fiscalYearIsOpen` (the fiscal year alone),
 * `isReadOnly` (expired) and `subscription` (`null` while active, otherwise
 * `{ state: 'grace'|'expired', kind, grace_ends_on, days_left, support_email }`).
 *
 * Defaults to postable outside a tenant (central pages never post).
 */
export function useOpenFiscalYear() {
    const page = usePage();

    const fiscalYearIsOpen = computed(() => page.props.tenant?.has_open_fiscal_year ?? true);
    const subscription = computed(() => page.props.tenant?.subscription ?? null);
    const isReadOnly = computed(() => subscription.value?.state === 'expired');
    const hasOpenFiscalYear = computed(() => fiscalYearIsOpen.value && !isReadOnly.value);

    return { hasOpenFiscalYear, fiscalYearIsOpen, isReadOnly, subscription };
}
