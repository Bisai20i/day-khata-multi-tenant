import { router } from '@inertiajs/vue3';
import { useToast } from '@/composables/useToast';

/**
 * Shows the server's read-only refusal (`errors.subscription`) as a toast.
 *
 * Listens to the router rather than watching `page.props.errors`: Inertia keeps
 * the previous errors object when a response repeats it, so a second identical
 * refusal on the same page would change nothing and stay silent.
 *
 * Only write visits count: a background reload that preserves errors reports
 * them again.
 *
 * @param {Record<string, string>} [initialErrors] errors of the first page load.
 */
export function installReadOnlyRefusalToast(initialErrors) {
    const { toast } = useToast();
    const writeVisits = new Set();
    const show = (message) => {
        if (message) {
            toast({ message, variant: 'danger', duration: 8000 });
        }
    };

    router.on('start', ({ detail: { visit } }) => {
        if (visit.method !== 'get') {
            writeVisits.add(visit.id);
        }
    });
    router.on('error', ({ detail: { errors, visitId } }) => {
        if (writeVisits.has(visitId)) {
            show(errors.subscription);
        }
    });
    router.on('finish', ({ detail: { visit } }) => writeVisits.delete(visit.id));

    show(initialErrors?.subscription);
}
