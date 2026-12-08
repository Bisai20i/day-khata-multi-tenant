import { ref, watch } from 'vue';

/**
 * The "Add another" tick of a create form, remembered per key in this
 * browser so it survives the form being closed and reopened. Storage may be
 * blocked or full (private window), so every access is guarded and the tick
 * simply lives in memory then.
 *
 * @param {string} key storage key, e.g. 'daykhata.sale.addAnother'
 * @returns {import('vue').Ref<boolean>}
 */
export function useAddAnotherPreference(key) {
    let stored = false;

    try {
        stored = window.localStorage.getItem(key) === '1';
    } catch {
        stored = false;
    }

    const addAnother = ref(stored);

    watch(addAnother, (value) => {
        try {
            window.localStorage.setItem(key, value ? '1' : '0');
        } catch {
            // Not remembered; the tick still works for this page.
        }
    });

    return addAnother;
}
