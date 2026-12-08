<script setup>
import { ref, watch } from 'vue';
import { X } from '@lucide/vue';

/**
 * A red error box the user can close. The dismissal only lasts for the message
 * it was clicked on: a different message (or the same one returning after the
 * error cleared) shows again, so a new problem is never hidden by an old click.
 */
const props = defineProps({
    message: { type: String, default: null },
});

const dismissed = ref(false);

watch(
    () => props.message,
    () => {
        dismissed.value = false;
    },
);
</script>

<template>
    <div
        v-if="message && !dismissed"
        class="mt-2 flex items-start gap-2 border-[1.5px] border-danger bg-danger-bg px-3 py-2 text-sm text-danger"
        role="alert"
    >
        <p class="min-w-0 flex-1">{{ message }}</p>
        <button
            type="button"
            class="flex size-5 shrink-0 items-center justify-center hover:bg-danger/10"
            aria-label="Dismiss"
            title="Dismiss"
            @click="dismissed = true"
        >
            <X class="size-3.5" />
        </button>
    </div>
</template>
