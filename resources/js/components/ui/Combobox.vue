<script setup>
import { computed } from 'vue';
import { Check, ChevronDown } from '@lucide/vue';
import {
    ComboboxAnchor,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxTrigger,
    ComboboxViewport,
} from 'reka-ui';
import { cn } from '@/lib/utils';

const props = defineProps({
    modelValue: { type: [String, Number, null], default: null },
    // Goes on the text input, so a <label for> focuses it.
    id: { type: String, default: undefined },
    // Declared so `aria-describedby` (kebab-case) lands on the text input
    // instead of falling through to the root wrapper element.
    ariaDescribedby: { type: String, default: undefined },
    // Same for `aria-label`: a per-row name for pickers that have no visible label.
    ariaLabel: { type: String, default: undefined },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Search…' },
    disabled: { type: Boolean, default: false },
    class: { type: [String, Array, Object], default: '' },
});

const emit = defineEmits(['update:modelValue']);

const modelValue = computed({
    get: () => props.modelValue,
    set: (value) => emit('update:modelValue', value),
});

function displayValue(value) {
    return props.options.find((option) => option.value === value)?.label ?? '';
}

// Filtering matches against this instead of the displayed label when an
// option supplies one - lets a caller (e.g. the item pickers on the Sales/
// Purchases Create forms) make an option findable by a second value, such
// as a barcode, without cluttering what's actually shown in the dropdown
// row or the input once selected.
function searchText(option) {
    return option.searchValue ?? option.label;
}
</script>

<template>
    <ComboboxRoot
        v-model="modelValue"
        :disabled="disabled"
        open-on-click
        class="relative w-full"
    >
        <ComboboxAnchor
            :class="cn(
                'flex h-9 w-full items-center justify-between border-[1.5px] border-border bg-bg-subtle px-3 transition-colors duration-150',
                'has-[input:focus]:border-primary has-[input:focus]:bg-white has-[input:focus]:[box-shadow:0_0_0_3px_var(--color-primary-focus-ring)]',
                disabled ? 'cursor-not-allowed opacity-50' : '',
                props.class,
            )"
        >
            <ComboboxInput
                :id="id"
                :aria-describedby="ariaDescribedby"
                :aria-label="ariaLabel"
                :display-value="displayValue"
                :placeholder="placeholder"
                :disabled="disabled"
                class="w-full bg-transparent text-[13px] text-text-base outline-none placeholder:text-text-faint disabled:cursor-not-allowed"
            />
            <ComboboxTrigger>
                <ChevronDown class="h-3.5 w-3.5 shrink-0 text-text-muted" />
            </ComboboxTrigger>
            <!-- Trailing action tied to this specific field (e.g. "+ add new") -
                 rendered inside the same bordered box instead of floating
                 beside it as its own button. -->
            <div v-if="$slots.addon" class="ml-2 flex h-9 shrink-0 items-center border-l-[1.5px] border-border pl-2">
                <slot name="addon" />
            </div>
        </ComboboxAnchor>
        <ComboboxPortal>
            <ComboboxContent
                class="z-50 min-w-[var(--reka-combobox-trigger-width)] border-[1.5px] border-border bg-white shadow-[0_8px_24px_rgba(0,0,0,.12)]"
                position="popper"
                :side-offset="4"
            >
                <ComboboxViewport class="max-h-60 overflow-y-auto p-1">
                    <ComboboxEmpty class="px-2.5 py-2 text-[13px] text-text-faint">
                        No results found.
                    </ComboboxEmpty>
                    <ComboboxItem
                        v-for="option in options"
                        :key="option.value"
                        :value="option.value"
                        :text-value="searchText(option)"
                        class="relative flex cursor-pointer select-none items-center justify-between gap-2 px-2.5 py-2 text-[13px] text-text-base outline-none data-[highlighted]:bg-primary-tint data-[highlighted]:text-primary"
                    >
                        <span class="flex flex-1 items-center justify-between gap-2">
                            <span>{{ option.label }}</span>
                            <span v-if="option.meta" :class="cn('shrink-0 text-xs font-semibold', option.metaClass)">{{ option.meta }}</span>
                        </span>
                        <ComboboxItemIndicator>
                            <Check class="h-3.5 w-3.5 text-primary" />
                        </ComboboxItemIndicator>
                    </ComboboxItem>
                </ComboboxViewport>
            </ComboboxContent>
        </ComboboxPortal>
    </ComboboxRoot>
</template>
