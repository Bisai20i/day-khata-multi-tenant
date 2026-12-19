<script setup>
import { computed } from 'vue';
import { findSimilarNames } from '@/lib/similarNames';

const SHOWN = 5;

const props = defineProps({
    name: {
        type: String,
        default: '',
    },
    // Built by chartNameEntries().
    entries: {
        type: Array,
        default: () => [],
    },
    // The record being edited, as { type, id }, so it never matches itself.
    exclude: {
        type: Object,
        default: null,
    },
});

const matches = computed(() => findSimilarNames(props.name, props.entries, props.exclude));
</script>

<template>
    <div role="status">
        <div v-if="matches.length" class="mt-1 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2 text-[12px] text-warning-text">
            <p class="font-semibold">Same or similar name already exists. You can still save.</p>
            <ul>
                <li v-for="match in matches.slice(0, SHOWN)" :key="`${match.type}-${match.id}`">
                    {{ match.name }} ({{ match.type }}<template v-if="match.parent"> under {{ match.parent }}</template
                    >)
                </li>
            </ul>
            <p v-if="matches.length > SHOWN">and {{ matches.length - SHOWN }} more</p>
        </div>
    </div>
</template>
