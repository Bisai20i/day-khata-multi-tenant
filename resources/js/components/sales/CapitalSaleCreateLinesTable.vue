<script setup>
import { Plus, X } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';

// The asset lines of a capital sale. A line is an asset account, the sale
// amount, a Taxable flag and a narration - there is no item, unit or stock, so
// the sale's staging row / lines table does not apply; this keeps the same
// column-header and row look (and the same compact inputs) instead. `lines`
// and `errors` are the parent form's own, edited in place.
defineProps({
    lines: { type: Array, default: () => [] },
    errors: { type: Object, default: () => ({}) },
    accountOptions: { type: Array, default: () => [] },
});

defineEmits(['add', 'remove']);

const LINE_GRID = '1.4fr 140px 80px 1fr 28px';
</script>

<template>
    <div>
        <!-- The grid keeps a minimum width and scrolls sideways on a phone instead of
             overflowing the card; the padding keeps the focus ring from being clipped. -->
        <div class="-m-1 overflow-x-auto p-1">
            <div class="min-w-[640px]">
                <div
                    class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase"
                    :style="{ gridTemplateColumns: LINE_GRID }"
                >
                    <span>Asset account sold <span aria-hidden="true">*</span></span>
                    <span class="text-right">Sale amount <span aria-hidden="true">*</span></span>
                    <span>VAT</span>
                    <span>Narration</span>
                    <span class="sr-only">Remove</span>
                </div>

                <div
                    v-for="(line, index) in lines"
                    :key="index"
                    class="mb-2 grid items-start gap-2"
                    :style="{ gridTemplateColumns: LINE_GRID }"
                >
                    <div>
                        <Combobox
                            :model-value="line.account_id"
                            :options="accountOptions"
                            placeholder="Select account"
                            :aria-label="`Asset account for line ${index + 1}`"
                            :aria-describedby="errors[`lines.${index}.account_id`] ? `capital-sale-line-${index}-account-error` : undefined"
                            @update:model-value="(v) => (line.account_id = v)"
                        />
                        <p v-if="errors[`lines.${index}.account_id`]" :id="`capital-sale-line-${index}-account-error`" class="mt-1 text-xs text-danger" role="alert">
                            {{ errors[`lines.${index}.account_id`] }}
                        </p>
                    </div>
                    <div>
                        <Input
                            v-model="line.amount"
                            class="text-right"
                            type="number"
                            min="0.01"
                            step="0.01"
                            inputmode="decimal"
                            placeholder="0.00"
                            required
                            :aria-label="`Amount for line ${index + 1}`"
                            :aria-describedby="errors[`lines.${index}.amount`] ? `capital-sale-line-${index}-amount-error` : undefined"
                        />
                        <p v-if="errors[`lines.${index}.amount`]" :id="`capital-sale-line-${index}-amount-error`" class="mt-1 text-xs text-danger" role="alert">
                            {{ errors[`lines.${index}.amount`] }}
                        </p>
                    </div>
                    <label class="flex h-9 items-center gap-1.5 text-xs text-text-muted">
                        <input
                            v-model="line.vatable"
                            type="checkbox"
                            class="size-4 border-[1.5px] border-border"
                            :aria-label="`VAT applies on line ${index + 1}`"
                        />
                        Taxable
                    </label>
                    <div>
                        <Input
                            v-model="line.narration"
                            type="text"
                            placeholder="Optional"
                            :aria-label="`Narration for line ${index + 1}`"
                            :aria-describedby="errors[`lines.${index}.narration`] ? `capital-sale-line-${index}-narration-error` : undefined"
                        />
                        <p v-if="errors[`lines.${index}.narration`]" :id="`capital-sale-line-${index}-narration-error`" class="mt-1 text-xs text-danger" role="alert">
                            {{ errors[`lines.${index}.narration`] }}
                        </p>
                    </div>
                    <button
                        v-if="lines.length > 1"
                        type="button"
                        class="mt-2 flex h-7 w-7 items-center justify-center text-text-muted transition-colors duration-150 hover:text-danger"
                        :aria-label="`Remove line ${index + 1} from capital sale`"
                        :title="`Remove line ${index + 1}`"
                        @click="$emit('remove', index)"
                    >
                        <X class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>
        </div>

        <Button variant="secondary" tone="purple" type="button" class="mt-1" @click="$emit('add')">
            <Plus class="h-3.5 w-3.5" /> Add line
        </Button>
    </div>
</template>
