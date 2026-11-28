<script setup>
import Button from '@/components/ui/Button.vue';

// "Also a supplier" / "Also a customer" checkbox for the party forms. Ticking
// it saves the party on both lists, linked to one shared ledger. The parent
// owns the form state and maps the server errors onto the props below.
defineProps({
    modelValue: {
        type: Boolean,
        default: false,
    },
    // Checkbox caption, e.g. "Also a supplier".
    label: {
        type: String,
        required: true,
    },
    // Permission / unlink-blocked reason from the server, shown in red.
    error: {
        type: String,
        default: null,
    },
    // Duplicate-warning message from the server; shows the amber notice with a
    // "Link anyway" button.
    duplicateWarning: {
        type: String,
        default: null,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    // Overrides the default muted helper line.
    hint: {
        type: String,
        default: null,
    },
    id: {
        type: String,
        default: 'both_party_toggle',
    },
});

defineEmits(['update:modelValue', 'confirm-duplicate']);
</script>

<template>
    <div>
        <div class="flex items-center gap-2">
            <input
                :id="id"
                type="checkbox"
                class="size-4 border-[1.5px] border-border"
                :checked="modelValue"
                :disabled="disabled"
                @change="$emit('update:modelValue', $event.target.checked)"
            />
            <label :for="id" class="text-sm font-semibold text-text-base">{{ label }}</label>
        </div>
        <p class="mt-1 text-xs text-text-muted">{{ hint ?? 'Saved to both lists and linked to one shared ledger.' }}</p>
        <p v-if="error" class="mt-1 text-sm text-danger">{{ error }}</p>
        <div v-if="duplicateWarning" class="mt-2 flex flex-col items-start gap-2 border-[1.5px] border-warning-text bg-warning-bg px-3 py-2" role="alert">
            <p class="text-[13px] text-warning-text">{{ duplicateWarning }}</p>
            <Button variant="secondary" tone="neutral" type="button" :disabled="disabled" @click="$emit('confirm-duplicate')">
                Link anyway
            </Button>
        </div>
    </div>
</template>
