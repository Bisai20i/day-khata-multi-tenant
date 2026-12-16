import { ref } from 'vue';

const DEFAULT_DURATION = 4000;

const toasts = ref([]);
let nextId = 0;

function dismiss(id) {
    toasts.value = toasts.value.filter((item) => item.id !== id);
}

function scheduleDismiss(item) {
    clearTimeout(item.timer);

    if (item.duration > 0) {
        item.timer = setTimeout(() => dismiss(item.id), item.duration);
    }
}

function toast({ message, variant = 'default', duration = DEFAULT_DURATION }) {
    // A global handler and a page's own handler can report the same failure:
    // an error already on screen stays up longer instead of stacking.
    const shown = variant === 'danger' && toasts.value.find((item) => item.variant === variant && item.message === message);

    if (shown) {
        scheduleDismiss(shown);

        return shown.id;
    }

    const item = { id: ++nextId, message, variant, duration };
    toasts.value.push(item);
    scheduleDismiss(item);

    return item.id;
}

export function useToast() {
    return { toasts, toast, dismiss };
}
