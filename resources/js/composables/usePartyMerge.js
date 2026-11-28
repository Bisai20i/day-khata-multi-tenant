import { onUnmounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const CANDIDATES_URL = '/parties/merge/candidates';
const PREVIEW_URL = '/parties/merge/preview';
const MERGE_URL = '/parties/merge';
const SEARCH_DEBOUNCE_MS = 250;
const MIN_QUERY_LENGTH = 2;

/** Laravel's XSRF-TOKEN cookie, which a plain fetch() POST has to echo back itself. */
function xsrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

const JSON_HEADERS = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
};

/** First validation message of a failed JSON response, else a generic one. */
async function failureMessage(response, fallback) {
    const body = await response.json().catch(() => null);
    const first = body?.errors ? Object.values(body.errors)[0]?.[0] : null;

    return first ?? body?.message ?? fallback;
}

/**
 * State and actions behind MergePartyModal: candidate search for the side the
 * user did not open the modal from, the read-only merge preview, and the
 * confirmed merge itself. Nothing is worked out in the browser - amounts in
 * the preview are server-formatted decimal strings, shown via lib/money.js.
 *
 * Both async reads are latest-wins: a sequence counter drops any response that
 * is no longer the most recent request, so a slow earlier answer can never
 * overwrite a newer one.
 */
export function usePartyMerge() {
    const results = ref({ customer: [], supplier: [] });
    const searching = ref({ customer: false, supplier: false });

    const preview = ref(null);
    const previewLoading = ref(false);
    const previewError = ref('');

    const processing = ref(false);
    const errors = ref({});

    const searchSeq = { customer: 0, supplier: 0 };
    const searchTimers = { customer: null, supplier: null };
    let previewSeq = 0;
    let submitting = false;

    function cancelSearch(type) {
        clearTimeout(searchTimers[type]);
        searchTimers[type] = null;
        searchSeq[type] += 1;
        searching.value[type] = false;
    }

    async function runSearch(type, q) {
        const seq = ++searchSeq[type];
        searching.value[type] = true;

        try {
            const response = await fetch(`${CANDIDATES_URL}?type=${encodeURIComponent(type)}&q=${encodeURIComponent(q)}`, {
                credentials: 'same-origin',
                headers: JSON_HEADERS,
            });

            if (seq !== searchSeq[type]) return;

            results.value[type] = response.ok ? ((await response.json()).data ?? []) : [];
        } catch {
            if (seq === searchSeq[type]) results.value[type] = [];
        } finally {
            if (seq === searchSeq[type]) searching.value[type] = false;
        }
    }

    /**
     * Debounced candidate lookup for `type` ('customer'|'supplier'); fills `results[type]`.
     * Results are cleared and `searching[type]` set as soon as the term changes.
     */
    function searchCandidates(type, q) {
        const term = (q ?? '').trim();

        cancelSearch(type);

        if (term.length < MIN_QUERY_LENGTH) {
            results.value[type] = [];

            return;
        }

        // The term changed, so rows from the previous term are stale: drop them
        // now (they must not be clickable) and show "searching" through the
        // debounce wait so "No matching ..." does not flash before the request.
        results.value[type] = [];
        searching.value[type] = true;

        searchTimers[type] = setTimeout(() => runSearch(type, term), SEARCH_DEBOUNCE_MS);
    }

    function clearResults(type) {
        cancelSearch(type);
        results.value[type] = [];
    }

    function clearPreview() {
        previewSeq += 1;
        preview.value = null;
        previewLoading.value = false;
        previewError.value = '';
    }

    async function loadPreview(customerId, supplierId) {
        const seq = ++previewSeq;
        preview.value = null;
        previewError.value = '';
        previewLoading.value = true;

        try {
            const response = await fetch(PREVIEW_URL, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { ...JSON_HEADERS, 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
                body: JSON.stringify({ customer_id: customerId, supplier_id: supplierId }),
            });

            if (seq !== previewSeq) return;

            if (!response.ok) {
                const message = await failureMessage(response, 'The merge preview could not be loaded.');

                if (seq === previewSeq) previewError.value = message;

                return;
            }

            const body = await response.json();

            if (seq === previewSeq) preview.value = body;
        } catch {
            if (seq === previewSeq) previewError.value = 'The merge preview could not be loaded.';
        } finally {
            if (seq === previewSeq) previewLoading.value = false;
        }
    }

    /**
     * Posts the confirmed merge; `onSuccess` runs after the server redirect (flash shows the result).
     *
     * `submitting` is a plain synchronous flag, not the reactive `processing`
     * ref: a very fast double click fires both handlers before Inertia's
     * onStart (or Vue's re-render that disables the button) has run, so the
     * guard has to be set in the same tick as the click, before router.post().
     */
    function submit({ customer_id, supplier_id, keep }, { onSuccess } = {}) {
        if (submitting || processing.value) return;

        submitting = true;
        processing.value = true;
        errors.value = {};

        const release = () => {
            submitting = false;
            processing.value = false;
        };

        try {
            router.post(
                MERGE_URL,
                { customer_id, supplier_id, keep, confirm: true },
                {
                    preserveScroll: true,
                    onError: (bag) => {
                        errors.value = bag ?? {};
                        release();
                    },
                    onSuccess: () => onSuccess?.(),
                    onFinish: release,
                },
            );
        } catch (error) {
            release();
            throw error;
        }
    }

    function reset() {
        clearResults('customer');
        clearResults('supplier');
        clearPreview();
        errors.value = {};
        // A request still in flight keeps its guard; only an idle composable is cleared.
        processing.value = submitting;
    }

    onUnmounted(() => {
        cancelSearch('customer');
        cancelSearch('supplier');
        previewSeq += 1;
    });

    return {
        results,
        searching,
        preview,
        previewLoading,
        previewError,
        processing,
        errors,
        searchCandidates,
        clearResults,
        clearPreview,
        loadPreview,
        submit,
        reset,
    };
}
