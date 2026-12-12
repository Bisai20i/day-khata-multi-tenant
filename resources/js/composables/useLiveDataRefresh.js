import { onBeforeUnmount, onMounted } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

/** Never start two background reloads closer together than this. */
const RELOAD_GAP_MS = 1_000;

/** A hung version request (e.g. after the laptop slept) is abandoned after this long. */
const FETCH_TIMEOUT_MS = 10_000;

/** Version-check poll while the tab is visible (the check itself is a trivial query). */
const POLL_MS = 20_000;

/**
 * The timer poll stops after this long without any input in the tab, so an
 * idle open tab does not keep the server session alive forever (every poll
 * goes through the session) nor query the server all night. Focus, visibility
 * and cross-tab pushes still work, and any input resumes the poll.
 */
const IDLE_STOP_MS = 10 * 60_000;

const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'wheel', 'touchstart'];

/** A visit or reload stuck longer than this no longer blocks the next one. */
const STALE_VISIT_MS = 60_000;

const CHANNEL_NAME = 'day-khata:data-changed';

/** Tiny JSON endpoint (route tenant.live.version): `{ version: string|null }`. */
const VERSION_URL = '/live-version';

/** The POS keeps itself fresh via usePosRefresh (partial reload + blockers). */
const POS_COMPONENT = 'Tenant/Sales/Pos';

/** Report pages are heavy: no timer poll (focus / visibility checks and broadcast still apply). */
const REPORT_URL = /^\/(hr\/)?reports(?:[/?#]|$)/;

function makeTabId() {
    return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/**
 * Keeps whatever page is open fresh without an F5 - call once from the app shell.
 *
 * A reload (`refresh()`) is a partial `router.reload()` of every prop the page
 * currently holds, which Inertia forces to preserveState + preserveScroll + async,
 * so form state, scroll position and open modals survive and a sync visit is
 * never interrupted. It only runs when data really changed:
 *  - the tab becomes visible, the window regains focus, or a 20s timer fires
 *    (timer skipped on report pages) -> `checkForChanges()`: a cheap GET of
 *    /live-version compared with the shared `dataVersion` prop; reload only on
 *    a difference. No `dataVersion` (central / platform / login pages) = feature
 *    off, for the checks and for the broadcast below; any fetch error, non-OK
 *    status, redirect to login or non-JSON body is "no information", never a
 *    change;
 *  - another tab announces over a BroadcastChannel that it just completed a
 *    successful non-GET visit (POST/PUT/PATCH/DELETE): instant `refresh()`, no
 *    version fetch. A hidden tab only marks itself stale and reloads when it
 *    next becomes visible / focused.
 *
 * Our own write needs no bookkeeping: its redirect response already carries a
 * fresh `dataVersion`. Skipped on the POS (usePosRefresh owns it) and while any
 * real visit is in flight. Our own reload is a GET, so it never broadcasts (no
 * ping-pong). HTTP / network errors of a background reload are swallowed.
 */
export function useLiveDataRefresh() {
    const page = usePage();
    const tabId = makeTabId();

    /** Visits between inertia:start and inertia:finish: id -> { method, prefetch, at }. */
    const activeVisits = new Map();
    let lastStartedAt = Date.now();
    let lastActivityAt = Date.now();
    let stale = false;
    let checking = false;
    let disposed = false;
    // Server version a background reload already failed on (403/404/500, e.g. the
    // record was deleted in another tab): not retried until the version moves on.
    let failedVersion = null;
    let pollTimer = null;
    let retryTimer = null;
    let channel = null;
    const removers = [];

    function hasVisitInFlight() {
        const now = Date.now();
        for (const [id, visit] of activeVisits) {
            if (now - visit.at >= STALE_VISIT_MS) {
                activeVisits.delete(id);
            } else if (!visit.prefetch) {
                return true;
            }
        }
        return false;
    }

    /**
     * A sale / purchase open for editing is left alone: if that bill was
     * retired elsewhere, reloading its URL redirects to the list and would
     * leave the open form half-refreshed.
     */
    function isEditingDocument() {
        return !!(page.props?.editingSale || page.props?.editingPurchase);
    }

    /** Re-runs a blocked refresh of a stale tab once, after `delay` ms. */
    function scheduleStaleRetry(delay) {
        if (retryTimer !== null) return;
        retryTimer = window.setTimeout(() => {
            retryTimer = null;
            if (stale) refresh();
        }, Math.max(delay, 50));
    }

    /**
     * `known` is a server state the caller just fetched; without it one is
     * fetched here. A build that differs from this page's is never reloaded
     * into: Inertia would answer such a background GET with a hard browser
     * reload and wipe whatever the user is typing - they get the new build on
     * their next normal navigation instead.
     */
    async function refresh(known = null) {
        if (disposed || typeof document === 'undefined' || document.visibilityState !== 'visible') return;
        if (page.component === POS_COMPONENT || isEditingDocument()) return;
        if (hasVisitInFlight()) return;

        const now = Date.now();
        if (now - lastStartedAt < RELOAD_GAP_MS) {
            // A stale tab must not wait for the next check: retry when the gap ends.
            if (stale) scheduleStaleRetry(RELOAD_GAP_MS - (now - lastStartedAt));
            return;
        }

        lastStartedAt = now;
        stale = false;

        let state = known;
        if (state === null) {
            try {
                state = await fetchServerState();
            } catch {
                state = null;
            }
        }
        if (disposed || state === null) return;
        if (state.asset !== null && state.asset !== String(page.version ?? '')) return;

        // Re-check after the await: the user may have started something meanwhile.
        if (document.visibilityState !== 'visible' || page.component === POS_COMPONENT || hasVisitInFlight()) {
            stale = true;
            scheduleStaleRetry(RELOAD_GAP_MS);
            return;
        }

        const triedVersion = state.version;

        router.reload({
            // Partial reload of exactly the props the page holds right now:
            // Inertia merges a partial response into the current props, so
            // optional / lazily-loaded props (loaded by a page's own partial
            // reload, e.g. for an open modal) are never dropped, which a plain
            // full reload would do.
            only: Object.keys(page.props ?? {}),
            preserveErrors: true,
            // A background refresh must never throw an error page or the
            // network-error handler over what the user is doing; the next
            // real action surfaces any genuine problem.
            onHttpException: () => {
                failedVersion = triedVersion;
                return false;
            },
            onNetworkError: () => false,
        });
    }

    /**
     * Fetches `{ version, asset }` (data version, deployed build); null means
     * "no usable information". `asset` is null when the server did not say.
     */
    async function fetchServerState() {
        const res = await fetch(VERSION_URL, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
            signal: globalThis.AbortSignal?.timeout?.(FETCH_TIMEOUT_MS),
        });
        if (!res.ok || !(res.headers.get('content-type') ?? '').includes('json')) return null;

        const body = await res.json();
        if (typeof body?.version !== 'string') return null;

        return { version: body.version, asset: typeof body.asset === 'string' ? body.asset : null };
    }

    /** Reloads only when the server's data version differs from the one this page was rendered with. */
    async function checkForChanges() {
        if (page.props?.dataVersion == null) return;
        if (typeof document === 'undefined' || document.visibilityState !== 'visible') return;
        if (page.component === POS_COMPONENT || hasVisitInFlight() || checking) return;

        checking = true;
        try {
            const state = await fetchServerState();

            // Re-read after the await: a visit that finished meanwhile already
            // brought a fresh version, and a still-running one will have it too.
            const current = page.props?.dataVersion;
            if (disposed || state === null || current == null || state.version === String(current)) return;
            if (state.version === failedVersion || hasVisitInFlight()) return;

            stale = true;
            await refresh(state);
        } catch {
            // Offline, aborted or bad JSON: ignore, the next trigger retries.
        } finally {
            checking = false;
        }
    }

    /** Tab visible / window focus: a push received while hidden wins, else a cheap check. */
    function markActive() {
        lastActivityAt = Date.now();
    }

    function onWake() {
        markActive();
        if (stale) {
            refresh();
        } else {
            checkForChanges();
        }
    }

    function onVisibilityChange() {
        if (document.visibilityState === 'visible') onWake();
    }

    function onPoll() {
        if (REPORT_URL.test(page.url ?? '')) return;
        if (Date.now() - lastActivityAt > IDLE_STOP_MS) return;
        checkForChanges();
    }

    function onDataChanged(event) {
        if (!event?.data || event.data.type !== 'data-changed' || event.data.tabId === tabId) return;
        // Feature off on pages without a dataVersion (login, central): never
        // replace such a page, or an open form, because another tab saved.
        if (page.component === POS_COMPONENT || page.props?.dataVersion == null) return;

        stale = true;
        refresh();
    }

    /** A blocked refresh of a stale tab is retried once the blocking visit ends. */
    function onVisitFinish(event) {
        const id = event.detail?.visit?.id;
        if (id !== undefined) activeVisits.delete(id);

        if (stale) scheduleStaleRetry(RELOAD_GAP_MS);
    }

    onMounted(() => {
        // Never return false from these: that would cancel a cancelable event.
        removers.push(
            router.on('start', (event) => {
                const visit = event.detail?.visit;
                if (visit?.id === undefined) return;
                activeVisits.set(visit.id, { method: String(visit.method ?? 'get').toLowerCase(), prefetch: !!visit.prefetch, at: Date.now() });
            }),
            router.on('success', (event) => {
                const visit = activeVisits.get(event.detail?.visitId);
                if (!visit || visit.prefetch || visit.method === 'get' || page.props?.dataVersion == null) return;

                // This tab already shows the fresh result (and fresh dataVersion) of its own write.
                lastStartedAt = Date.now();
                try {
                    channel?.postMessage({ type: 'data-changed', tabId });
                } catch {
                    // A closed / unavailable channel only costs the instant push.
                }
            }),
            router.on('finish', onVisitFinish),
        );

        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('focus', onWake);
        ACTIVITY_EVENTS.forEach((name) => window.addEventListener(name, markActive, { passive: true }));
        pollTimer = window.setInterval(onPoll, POLL_MS);

        try {
            if (typeof BroadcastChannel !== 'undefined') {
                channel = new BroadcastChannel(CHANNEL_NAME);
                channel.onmessage = onDataChanged;
            }
        } catch {
            channel = null;
        }
    });

    onBeforeUnmount(() => {
        disposed = true;
        removers.splice(0).forEach((remove) => remove());
        document.removeEventListener('visibilitychange', onVisibilityChange);
        window.removeEventListener('focus', onWake);
        ACTIVITY_EVENTS.forEach((name) => window.removeEventListener(name, markActive));
        if (pollTimer !== null) window.clearInterval(pollTimer);
        if (retryTimer !== null) window.clearTimeout(retryTimer);
        pollTimer = null;
        retryTimer = null;

        try {
            channel?.close();
        } catch {
            // Already closed.
        }
        channel = null;
        activeVisits.clear();
    });

    return { refresh, checkForChanges };
}
