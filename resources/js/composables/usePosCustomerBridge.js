import { nextTick, ref } from 'vue';
import { findCreatedByName } from '@/lib/formModal';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

/**
 * Quick "+ New customer" bridge. PosCustomerModal posts with `quick_add`, so
 * POST /customers redirects back to /pos and this page instance stays mounted
 * (carts, payment fields and the rest of the till state are untouched) while
 * its props reload. The new customer is then picked out of the reloaded list
 * by name - the endpoint replies with a redirect, not JSON, so no id comes
 * back - once the props have been patched in (next tick). The modal being open
 * blocks usePosRefresh's background reload for the whole round trip.
 */
export function usePosCustomerBridge({ props, form, toast }) {
    const t = useSalesEntryLabels();
    const customerModalOpen = ref(false);

    function openCustomerModal() {
        customerModalOpen.value = true;
    }

    async function onCustomerCreated(name) {
        customerModalOpen.value = false;
        await nextTick();
        const match = findCreatedByName(props.customers, name);
        if (match) form.customer_id = match.id;
        // POS has no flash watcher (CustomerController's flash goes unshown here).
        toast({ message: t('Customer added.'), variant: 'success' });
    }

    return { customerModalOpen, openCustomerModal, onCustomerCreated };
}
