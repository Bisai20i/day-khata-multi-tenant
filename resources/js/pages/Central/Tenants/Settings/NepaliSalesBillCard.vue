<script setup>
import Card from '@/components/ui/Card.vue';
import CheckboxField from '@/components/ui/CheckboxField.vue';

/**
 * Nepali sales bill toggle for the tenant settings form. Bound to the parent
 * form's `nepali_sales_bill_enabled` field and saved with "Save changes".
 */
defineProps({
    modelValue: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);
</script>

<template>
    <Card variant="panel" title="Sales bill language" class="bg-bg-surface p-4 sm:p-5">
        <CheckboxField
            id="nepali_sales_bill_enabled"
            label="Nepali sales bill"
            :model-value="modelValue"
            :hint-as-tooltip="false"
            hint="Prints this company's sales bills in Nepali (Devanagari) and shows Nepali labels on the sales entry screens."
            @update:model-value="emit('update:modelValue', $event)"
        />
        <p v-if="error" class="mt-1 text-sm text-danger">{{ error }}</p>
    </Card>
</template>
