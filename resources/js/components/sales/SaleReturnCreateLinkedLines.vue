<script setup>
import Input from '@/components/ui/Input.vue';
import { formatMoney, formatQuantity, formatRate } from '@/lib/money';

defineProps({
    lines: { type: Array, default: () => [] },
    quantities: { type: Object, required: true },
    bonusQuantities: { type: Object, required: true },
    credits: { type: Object, required: true },
    bonuses: { type: Object, required: true },
    // Server errors per sale line: { [sale_line_id]: [message, ...] }. The page maps the
    // payload's `lines.N.*` keys back to the row, since blank rows are not sent.
    lineErrors: { type: Object, default: () => ({}) },
});

defineEmits(['update:quantity', 'update:bonusQuantity']);

const GRID_COLUMNS = '1fr 80px 80px 80px 90px 100px 100px 100px';
</script>

<template>
    <div class="overflow-x-auto">
        <div class="min-w-[860px]">
            <div class="mb-3 flex items-center gap-1.5">
                <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">On the invoice</span>
                <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ lines.length }}</span>
            </div>

            <div class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :style="{ gridTemplateColumns: GRID_COLUMNS }">
                <span>Item</span>
                <span class="text-right">Sold</span>
                <span class="text-right">Returned</span>
                <span class="text-right">Left</span>
                <span class="text-right">Rate</span>
                <span class="text-right">Return qty (max: Left)</span>
                <span class="text-right">Bonus qty</span>
                <span class="text-right">Credit</span>
            </div>

            <div
                v-for="line in lines"
                :key="line.sale_line_id"
                class="mb-2 grid items-start gap-2"
                :style="{ gridTemplateColumns: GRID_COLUMNS }"
            >
                <span class="block pt-2 text-sm text-text-base">
                    {{ line.item }}
                    <span v-if="line.unit" class="text-text-faint">({{ line.unit }})</span>
                </span>
                <span class="block pt-2 text-right text-sm text-text-muted">{{ formatQuantity(line.quantity) }}</span>
                <span class="block pt-2 text-right text-sm text-text-muted">{{ formatQuantity(line.returned) }}</span>
                <span class="block pt-2 text-right text-sm font-semibold text-text-base">{{ formatQuantity(line.remaining) }}</span>
                <span class="block pt-2 text-right text-sm text-text-muted">{{ formatRate(line.rate) }}</span>
                <Input
                    :model-value="quantities[line.sale_line_id] ?? ''"
                    class="text-right"
                    type="text"
                    inputmode="decimal"
                    placeholder="0"
                    :aria-label="`Return quantity for ${line.item}`"
                    :aria-describedby="lineErrors[line.sale_line_id]?.length ? `sales-return-line-${line.sale_line_id}-error` : undefined"
                    @keydown.enter.prevent
                    @update:model-value="(value) => $emit('update:quantity', line.sale_line_id, value)"
                />
                <!-- Bonus/free units come back at zero value and only
                     restock (audit section 3 "Sales"); a line that
                     carried no bonus has nothing to return. -->
                <Input
                    :model-value="bonusQuantities[line.sale_line_id] ?? ''"
                    class="text-right"
                    type="text"
                    inputmode="decimal"
                    :disabled="!line.bonus_quantity || line.bonus_remaining === '0.0000'"
                    :placeholder="line.bonus_remaining && line.bonus_remaining !== '0.0000' ? `0 of ${formatQuantity(line.bonus_remaining)}` : '-'"
                    :aria-label="`Bonus quantity to return for ${line.item}`"
                    :aria-describedby="lineErrors[line.sale_line_id]?.length ? `sales-return-line-${line.sale_line_id}-error` : undefined"
                    @keydown.enter.prevent
                    @update:model-value="(value) => $emit('update:bonusQuantity', line.sale_line_id, value)"
                />
                <span class="block pt-2 text-right text-[13px] font-semibold text-text-strong">
                    <template v-if="credits[line.sale_line_id]?.error">
                        <span class="text-xs font-normal text-danger" role="alert">{{ credits[line.sale_line_id].error }}</span>
                    </template>
                    <template v-else-if="bonuses[line.sale_line_id]?.error">
                        <span class="text-xs font-normal text-danger" role="alert">{{ bonuses[line.sale_line_id].error }}</span>
                    </template>
                    <template v-else-if="credits[line.sale_line_id]">
                        {{ formatMoney(credits[line.sale_line_id].net) }}
                    </template>
                    <template v-else>-</template>
                </span>
                <div
                    v-if="lineErrors[line.sale_line_id]?.length"
                    :id="`sales-return-line-${line.sale_line_id}-error`"
                    class="col-span-full text-xs text-danger"
                    role="alert"
                >
                    <p v-for="message in lineErrors[line.sale_line_id]" :key="message" data-server-error>{{ message }}</p>
                </div>
            </div>
        </div>
    </div>
</template>
