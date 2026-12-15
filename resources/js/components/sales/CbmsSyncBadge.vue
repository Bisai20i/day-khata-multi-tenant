<script setup>
import { computed } from 'vue';
import Badge from '@/components/ui/Badge.vue';

// Read-only IRD CBMS sync state of a sale. Renders nothing without a status
// (no log row, or the company is not in IRD mode). Retrying is a central-admin action.
const props = defineProps({
    status: { type: String, default: null },
    message: { type: String, default: null },
});

const states = {
    pending: { label: 'Queued for IRD', variant: 'neutral' },
    syncing: { label: 'Sending to IRD', variant: 'info' },
    sent: { label: 'Sent to IRD', variant: 'success' },
    failed: { label: 'IRD sync failed', variant: 'danger' },
    needs_review: { label: 'IRD needs review', variant: 'warning' },
    skipped: { label: 'Not reported', variant: 'neutral' },
};

const state = computed(() => states[props.status] ?? null);
</script>

<template>
    <Badge v-if="state" :variant="state.variant" :title="message || state.label">
        {{ state.label }}
    </Badge>
</template>
