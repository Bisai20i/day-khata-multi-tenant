<script setup>
import { ChevronDown, ChevronUp } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';

// Sticky bottom bar of a sales return: the same markup and look as
// SaleCreateTotalsBar, but with the figures a credit note carries (VAT and TDS
// reversed, the signed Round Off share) instead of a bill's subtotal and
// discount. `cells` is [{ label, value, title?, total? }] with `value` already
// formatted by the page, which owns the exact-decimal maths; null hides the
// figures until there is something to show.
defineProps({
    cells: { type: Array, default: null },
    canSubmit: { type: Boolean, default: false },
    processing: { type: Boolean, default: false },
    submitLabel: { type: String, default: 'Post sales return' },
    processingLabel: { type: String, default: 'Posting...' },
    moreOptionsLabel: { type: String, default: 'Refund (account, cash / bank split)' },
    // Why the submit button is disabled right now (computed by the page); blank when it is not.
    blockedReason: { type: String, default: '' },
    // The unlinked form has an item typed in its staging row but not added: it will not be on the return.
    stagingPending: { type: Boolean, default: false },
});

const showMoreOptions = defineModel('showMoreOptions', { type: Boolean, default: false });

defineEmits(['cancel']);
</script>

<template>
    <!-- Totals + actions: pinned to the bottom of the scroll area so the
         credit note total and the Post button never scroll out of view. -->
    <div class="sticky -bottom-4 z-10 -mx-4 -mb-4 mt-auto flex flex-col gap-3 border-t-[1.5px] border-border bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(0,0,0,.08)] sm:-bottom-6 sm:-mx-6 sm:-mb-6 sm:px-6">
        <div v-if="cells" class="border-[1.5px] border-border">
            <table class="w-full table-auto border-collapse text-sm">
                <thead>
                    <tr class="divide-x divide-border border-b-[1.5px] border-border bg-bg-subtle">
                        <th
                            v-for="cell in cells"
                            :key="cell.label"
                            class="px-3 py-1.5 text-left text-[10px] font-bold tracking-[.8px] uppercase"
                            :class="cell.total ? 'bg-primary-tint text-primary' : 'text-text-muted'"
                            :title="cell.title"
                        >
                            {{ cell.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="divide-x divide-border">
                        <td
                            v-for="cell in cells"
                            :key="cell.label"
                            class="px-3 py-1.5"
                            :class="cell.total ? 'bg-primary-tint text-base font-extrabold text-primary' : 'font-bold text-text-strong'"
                        >
                            {{ cell.value }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="stagingPending" class="border-[1.5px] border-warning-text bg-warning-bg px-3 py-1.5 text-xs text-warning-text">
            An item is typed but not added yet. Press "Add item", or it will not be on this return.
        </p>

        <p v-if="!canSubmit && !processing" class="text-xs text-text-muted" role="status">
            {{ blockedReason || 'Fill in the return date and the quantities to return to post.' }}
        </p>

        <div class="flex items-center justify-between gap-2">
            <button
                type="button"
                class="flex items-center gap-1 text-xs font-semibold text-text-muted hover:text-primary"
                :aria-expanded="showMoreOptions"
                @click="showMoreOptions = !showMoreOptions"
            >
                <ChevronUp v-if="showMoreOptions" class="h-3.5 w-3.5" />
                <ChevronDown v-else class="h-3.5 w-3.5" />
                {{ moreOptionsLabel }}
            </button>

            <div class="flex items-center gap-2">
                <Button variant="secondary" tone="purple" type="button" @click="$emit('cancel')">Cancel</Button>
                <Button variant="primary" tone="purple" type="submit" :loading="processing" :disabled="!canSubmit">
                    {{ processing ? processingLabel : submitLabel }}
                </Button>
            </div>
        </div>
    </div>
</template>
