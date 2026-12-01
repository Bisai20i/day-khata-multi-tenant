import { onBeforeUnmount, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';

/**
 * The catalogue props PosController::index() sends that another tab, user or
 * till can change underneath an open POS: items (with their `current_stock`),
 * what that stock covers, categories, customers and areas. Settings, accounts,
 * stores and branch props are left alone - they change rarely and some feed
 * one-time snapshots (e.g. the active invoice type).
 */
const REFRESHED_PROPS = ['items', 'stockScope', 'categories', 'customers', 'areas'];

/** Never reload more often than this, whatever triggers it. */
const MIN_GAP_MS = 15_000;

/** Background poll while the tab is visible. */
const POLL_MS = 60_000;

/** A reload stuck longer than this no longer blocks the next one. */
const STALE_IN_FLIGHT_MS = 60_000;

/** sessionStorage keys of usePosCheckout's bounce back to /pos. */
const PENDING_BRIDGE_KEYS = ['pos-last-receipt'];

function hasPendingBridge() {
    try {
        return PENDING_BRIDGE_KEYS.some((key) => sessionStorage.getItem(key) !== null);
    } catch {
        return false;
    }
}

/**
 * Keeps the POS catalogue fresh without an F5: a partial, async Inertia reload
 * of REFRESHED_PROPS when the tab becomes visible or the window regains focus,
 * and every POLL_MS while visible.
 *
 * router.reload() always forces preserveState/preserveScroll and runs as an
 * async visit, so the page instance - and with it the form, carts, payment
 * fields and any open modal - is kept, and it never interrupts a sync visit
 * such as POST /sales (a POST to another URL cancels this reload instead).
 * Everything derived from these props in Pos.vue is a computed, so it simply
 * re-derives; nothing copies them into a ref.
 *
 * `blockers` are refs/getters; any truthy one skips the reload (a sale being
 * posted, the receipt or new-customer modal open, ...).
 */
export function usePosRefresh({ blockers = [] }) {
    let lastStartedAt = Date.now();
    let inFlightSince = null;
    let pollTimer = null;

    function isBlocked() {
        return blockers.some((blocker) => (typeof blocker === 'function' ? blocker() : blocker?.value));
    }

    function refresh() {
        if (document.visibilityState !== 'visible') return;

        const now = Date.now();
        if (inFlightSince !== null && now - inFlightSince < STALE_IN_FLIGHT_MS) return;
        if (now - lastStartedAt < MIN_GAP_MS) return;
        if (isBlocked() || hasPendingBridge()) return;

        lastStartedAt = now;
        inFlightSince = now;

        router.reload({
            only: REFRESHED_PROPS,
            preserveErrors: true,
            // A background refresh must never throw an error page or the
            // network-error handler over the till; the next real action will
            // surface any genuine problem.
            onHttpException: () => false,
            onNetworkError: () => false,
            onFinish: () => {
                inFlightSince = null;
            },
        });
    }

    function onVisibilityChange() {
        if (document.visibilityState === 'visible') refresh();
    }

    onMounted(() => {
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('focus', refresh);
        pollTimer = window.setInterval(refresh, POLL_MS);
    });

    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', onVisibilityChange);
        window.removeEventListener('focus', refresh);
        if (pollTimer !== null) window.clearInterval(pollTimer);
        pollTimer = null;
    });

    return { refresh };
}
