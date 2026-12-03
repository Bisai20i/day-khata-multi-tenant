<script setup>
import { computed, ref } from 'vue';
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
    useFilter,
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

// Mounting one reka-ui item per option makes opening a picker with thousands
// of options (the item pickers on Sales/Purchases/Quotation) very slow, so a
// long list renders only its first MAX_RENDERED matches for what is typed so
// far. Short lists are passed through untouched. reka-ui still applies its own
// identical filter on top, so highlighting and Enter-to-select behave as before.
const MAX_RENDERED = 100;
const { contains } = useFilter({ sensitivity: 'base' });
const typedText = ref('');

const renderedOptions = computed(() => {
    if (props.options.length <= MAX_RENDERED) {
        return props.options;
    }

    const needle = typedText.value;
    if (needle === '') {
        const firstOptions = props.options.slice(0, MAX_RENDERED);
        const selected = props.options.find((option) => option.value === props.modelValue);

        // Keep the current selection mounted so its check mark shows and the
        // list highlights it on open, even when it is beyond the cap.
        return selected && !firstOptions.includes(selected) ? [selected, ...firstOptions] : firstOptions;
    }

    const matches = [];
    for (const option of props.options) {
        if (contains(searchText(option), needle)) {
            matches.push(option);
            if (matches.length >= MAX_RENDERED) break;
        }
    }

    return matches;
});

function onOpenChange(isOpen) {
    if (!isOpen) typedText.value = '';
}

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
        @update:open="onOpenChange"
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
                @input="typedText = $event.target.value"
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
                        v-for="option in renderedOptions"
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
