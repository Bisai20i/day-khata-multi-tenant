<script setup>
import InfoTip from '@/components/ui/InfoTip.vue';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
// "Export sale": a zero-rated Full Tax invoice. The server then forces VAT to 0
// and treats the whole bill as non-taxable, so the toggle only makes sense on
// the Full Tax invoice type (the parent disables or hides it otherwise).
defineProps({
    modelValue: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);
</script>

<template>
    <div class="border-[1.5px] border-border bg-bg-subtle px-4 py-3">
        <div class="flex items-center gap-2.5">
            <input
                id="sale-is-export"
                type="checkbox"
                :checked="modelValue"
                :disabled="disabled"
                class="size-4 shrink-0 border-[1.5px] border-border disabled:cursor-not-allowed disabled:opacity-50"
                @change="emit('update:modelValue', $event.target.checked)"
            />
            <label for="sale-is-export" :class="['text-[13px] font-semibold text-text-base', disabled ? 'opacity-50' : 'cursor-pointer']">
                {{ t('Export sale (zero-rated, 0% VAT)') }}
            </label>
            <InfoTip :text="t('Goods or services sold to a buyer outside Nepal. Issued as a Full Tax invoice with no VAT charged; the whole amount is non-taxable.')" />
        </div>
        <p v-if="error" class="mt-1 text-sm text-danger">{{ error }}</p>
    </div>
</template>
