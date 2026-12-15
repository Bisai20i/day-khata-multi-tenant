<script setup>
import { computed } from 'vue';
import { ChevronRight } from '@lucide/vue';

const props = defineProps({
    requestPayload: { type: [Object, Array], default: null },
    responseBody: { type: String, default: null },
});

// The payload is shown as the server stored it; display only, so no number handling.
const payloadText = computed(() => (props.requestPayload ? JSON.stringify(props.requestPayload, null, 2) : ''));

const preClass = 'max-h-96 overflow-auto border-t border-border-soft bg-bg-subtle p-3 text-xs leading-relaxed break-words whitespace-pre-wrap text-text-base';
const summaryClass =
    'flex cursor-pointer list-none items-center gap-2 px-4 py-3 text-sm font-semibold text-text-strong focus-visible:outline-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden';
</script>

<template>
    <div class="flex flex-col gap-3">
        <details class="group border-[1.5px] border-border bg-bg-surface">
            <summary :class="summaryClass">
                <ChevronRight class="size-4 transition-transform duration-150 group-open:rotate-90" aria-hidden="true" />
                Request sent to IRD
            </summary>
            <pre v-if="payloadText" :class="preClass" tabindex="0" aria-label="Request payload">{{ payloadText }}</pre>
            <p v-else class="border-t border-border-soft px-4 py-3 text-sm text-text-muted">No request has been recorded yet.</p>
        </details>

        <details class="group border-[1.5px] border-border bg-bg-surface">
            <summary :class="summaryClass">
                <ChevronRight class="size-4 transition-transform duration-150 group-open:rotate-90" aria-hidden="true" />
                IRD response
            </summary>
            <pre v-if="responseBody" :class="preClass" tabindex="0" aria-label="Response body">{{ responseBody }}</pre>
            <p v-else class="border-t border-border-soft px-4 py-3 text-sm text-text-muted">No response has been recorded yet.</p>
        </details>
    </div>
</template>
