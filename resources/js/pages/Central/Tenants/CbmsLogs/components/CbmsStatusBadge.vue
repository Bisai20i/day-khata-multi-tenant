<script setup>
import { computed } from 'vue';
import Badge from '@/components/ui/Badge.vue';
import { CBMS_STATUSES, statusLabel } from './cbmsFormat';

const props = defineProps({
    status: { type: String, default: '' },
});

const variant = computed(() => CBMS_STATUSES[props.status]?.variant ?? 'neutral');
</script>

<template>
    <Badge :variant="variant" pill>{{ statusLabel(status) }}</Badge>
</template>
