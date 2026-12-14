<script setup>
import Card from '@/components/ui/Card.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';

/**
 * IRD e-billing mode toggle for the tenant settings form. Bound to the parent
 * form's `ird_mode_enabled` field and saved with the main "Save changes".
 */
defineProps({
    modelValue: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);
</script>

<template>
    <Card variant="panel" title="IRD e-billing" class="bg-bg-surface p-4 sm:p-5">
        <CheckboxField
            id="ird_mode_enabled"
            label="IRD e-billing mode"
            :model-value="modelValue"
            :hint-as-tooltip="false"
            hint="For businesses registered with the Inland Revenue Department for e-billing. Printed invoices become locked (correct them with a credit note), invoices follow one shared number sequence, and later billing features switch on. Leave off for businesses that need free editing."
            @update:model-value="emit('update:modelValue', $event)"
        />
        <p v-if="error" class="mt-1 text-sm text-danger">{{ error }}</p>
    </Card>
</template>
