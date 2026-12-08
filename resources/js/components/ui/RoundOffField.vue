<script setup>
import { computed, ref, watch } from 'vue';
import { WandSparkles, X } from '@lucide/vue';
import Input from '@/components/ui/Input.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';
import { formatMoney, parseMoney } from '@/lib/money';
import { normalizeRoundOff, suggestRoundOff } from '@/lib/roundOff';

/**
 * The signed Round Off box shared by the sale and purchase create screens:
 * + adds to the bill, - reduces it. Always manual; the chip only offers the
 * amount that takes the bill to the nearest multiple of the tenant's
 * Round Off step, and applies it on click.
 *
 * `totalBeforeRoundOff` is the bill total with Round Off taken back out (see
 * totalBeforeRoundOff() in @/lib/roundOff), or null while the bill cannot be
 * totalled yet, which hides the suggestion.
 */
const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    totalBeforeRoundOff: { type: String, default: null },
    precision: { type: String, default: '1' },
    error: { type: String, default: '' },
    id: { type: String, default: 'round_off' },
    // Compact: no label row and a short input, for sitting inside a totals
    // table cell whose column header already says "Round off".
    compact: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const suggestion = computed(() =>
    props.totalBeforeRoundOff === null ? null : suggestRoundOff(props.totalBeforeRoundOff, props.precision),
);

// Already applied: nothing left to offer, and the chip would only repeat the box.
const showSuggestion = computed(() => {
    if (suggestion.value === null) return false;

    const cleaned = normalizeRoundOff(props.modelValue);
    const entered = parseMoney(cleaned === '' ? '0' : cleaned);

    return !entered.ok || entered.value !== suggestion.value;
});

// The server's error can be closed; a different message shows again.
const errorDismissed = ref(false);
watch(
    () => props.error,
    () => {
        errorDismissed.value = false;
    },
);

function signed(value) {
    return (value[0] === '-' ? '' : '+') + formatMoney(value);
}
</script>

<template>
    <div class="flex flex-col">
        <div v-if="!compact" class="mb-1 flex items-center gap-1">
            <Label :for="id">Round off</Label>
            <InfoTip text="A small + or - amount that rounds the bill total. + adds to the bill, - reduces it." />
        </div>
        <!-- Compact: a fixed-size icon button beside the input, always
             rendered (disabled when there is nothing to apply) so applying
             a suggestion never shifts the totals row. -->
        <div v-if="compact" class="flex items-center gap-1">
            <Input
                :id="id"
                :model-value="modelValue"
                type="text"
                inputmode="decimal"
                autocomplete="off"
                placeholder="0.00"
                aria-label="Round off"
                class="h-7 w-24 px-2 text-sm font-bold"
                @update:model-value="(v) => emit('update:modelValue', v)"
            />
            <button
                type="button"
                class="flex size-7 shrink-0 items-center justify-center border-[1.5px] border-border text-primary hover:bg-primary-tint disabled:cursor-not-allowed disabled:text-text-muted disabled:opacity-50 disabled:hover:bg-transparent"
                :disabled="!showSuggestion"
                :title="showSuggestion ? `Auto round off: ${signed(suggestion)} (nearest ${precision})` : 'Already rounded'"
                :aria-label="showSuggestion ? `Auto round off ${signed(suggestion)}` : 'Auto round off (already rounded)'"
                @click="emit('update:modelValue', suggestion)"
            >
                <WandSparkles class="size-3.5" />
            </button>
        </div>
        <template v-else>
            <Input
                :id="id"
                :model-value="modelValue"
                type="text"
                inputmode="decimal"
                autocomplete="off"
                placeholder="0.00"
                @update:model-value="(v) => emit('update:modelValue', v)"
            />
            <button
                v-if="showSuggestion"
                type="button"
                class="mt-1 self-start text-xs font-semibold text-primary hover:underline"
                :title="`Round the bill to the nearest ${precision}`"
                @click="emit('update:modelValue', suggestion)"
            >
                Suggested {{ signed(suggestion) }} &middot; Apply
            </button>
        </template>
        <p
            v-if="error && !errorDismissed"
            :class="['flex items-start gap-1 text-danger', compact ? 'mt-0.5 text-xs' : 'mt-1 text-sm']"
            role="alert"
        >
            <span class="min-w-0 flex-1">{{ error }}</span>
            <button
                type="button"
                class="flex size-4 shrink-0 items-center justify-center hover:bg-danger/10"
                aria-label="Dismiss round off error"
                title="Dismiss"
                @click="errorDismissed = true"
            >
                <X class="size-3" />
            </button>
        </p>
    </div>
</template>
