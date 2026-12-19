<script setup>
import { computed } from 'vue';
import Card from '@/components/ui/Card.vue';
import Label from '@/components/ui/Label.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
/**
 * The mandatory reason for correcting a printed invoice (credit note +
 * replacement). v-model on the text; the server enforces 10-500 characters
 * (SaleController::correct()), this only mirrors that so the cashier sees it
 * before pressing the button.
 */
const props = defineProps({
    modelValue: { type: String, default: '' },
    // The server's message for `reason` (form.errors.reason).
    error: { type: String, default: '' },
    minLength: { type: Number, default: 10 },
    maxLength: { type: Number, default: 500 },
});

defineEmits(['update:modelValue']);

const trimmedLength = computed(() => (props.modelValue ?? '').trim().length);
const remaining = computed(() => Math.max(props.minLength - trimmedLength.value, 0));
const isLongEnough = computed(() => trimmedLength.value >= props.minLength);
</script>

<template>
    <Card variant="panel" :title="t('Reason for correction')" class="!p-4">
        <Label for="sale-correction-reason" class="mb-1">
            {{ t('Why is this invoice being corrected?') }} <span class="text-danger" aria-hidden="true">*</span>
        </Label>
        <textarea
            id="sale-correction-reason"
            :value="modelValue"
            :maxlength="maxLength"
            rows="2"
            required
            :placeholder="t('e.g. Wrong rate entered on the second line')"
            :aria-invalid="error ? 'true' : undefined"
            aria-describedby="sale-correction-reason-hint sale-correction-reason-error"
            class="w-full border-[1.5px] border-border bg-bg-subtle px-3 py-2 text-[13px] text-text-base transition-colors duration-150 outline-none placeholder:text-text-faint focus:border-primary focus:bg-white focus:[box-shadow:0_0_0_3px_var(--color-primary-focus-ring)] aria-invalid:border-danger"
            @input="$emit('update:modelValue', $event.target.value)"
        ></textarea>
        <p id="sale-correction-reason-hint" :class="['mt-1 text-xs', isLongEnough ? 'text-text-muted' : 'text-warning-text']">
            <template v-if="isLongEnough">{{ trimmedLength }} / {{ maxLength }} {{ t('characters') }}</template>
            <template v-else>{{ t('{min} characters minimum ({remaining} more needed)', { min: minLength, remaining }) }}</template>
        </p>
        <p v-if="error" id="sale-correction-reason-error" class="mt-1 text-sm text-danger" role="alert">{{ error }}</p>
    </Card>
</template>
