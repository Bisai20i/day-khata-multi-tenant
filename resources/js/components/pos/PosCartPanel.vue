<script setup>
import { FileText, Minus, Plus, ScanBarcode, SplitSquareHorizontal, X } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Badge from '@/components/ui/Badge.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Tooltip from '@/components/ui/Tooltip.vue';
import { usePermissions } from '@/composables/usePermissions';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
/**
 * Cart column, top half of the POS right-hand side: customer picker plus the
 * cart lines list. Presentational only - `Sales/Pos.vue` owns the cart state
 * and every mutation below (quantity stepping, splitting, removal)
 * arrives as an emitted event. The root uses `display: contents` so its
 * children still lay out as direct flex items of the `.pos-right` column.
 * The customer field wrapper is handed back through `customer-wrapper` (a
 * function ref) so the F4 shortcut can still focus it.
 */
const props = defineProps({
    form: { type: Object, required: true },
    customerOptions: { type: Array, default: () => [] },
    itemsById: { type: Object, default: () => ({}) },
    isRateMissing: { type: Function, required: true },
});

const emit = defineEmits([
    'new-customer',
    'estimate',
    'clear-cart',
    'remove-line',
    'increment-qty',
    'decrement-qty',
    'warn-overstock',
    'toggle-discount-type',
    'split-line',
    'customer-wrapper',
]);

const bindCustomerWrapper = (element) => emit('customer-wrapper', element);

// "+ New" posts to POST /customers (customers.create, ROUTE-MAP shared lookup
// item 3), so it is hidden from a cashier without that key.
const { can } = usePermissions();
</script>

<template>
    <div class="contents">
        <div class="shrink-0">
            <div class="flex items-center gap-2">
                <div :ref="bindCustomerWrapper" class="relative flex-1">
                    <Combobox
                        :model-value="form.customer_id"
                        :options="customerOptions"
                        :placeholder="t('Select customer… (F4)')"
                        @update:model-value="(v) => (form.customer_id = v)"
                    />
                </div>
                <Button v-if="can('customers.create')" variant="secondary" tone="purple" type="button" class="h-9 cursor-pointer" :aria-label="t('Add a new customer')" @click="emit('new-customer')">
                    <Plus class="h-3.5 w-3.5" /> {{ t('New') }}
                </Button>
            </div>
            <p v-if="form.errors.customer_id" class="mt-1 text-sm text-danger">{{ form.errors.customer_id }}</p>
        </div>

        <Card
            variant="panel"
            class="shrink !border-b-0 lg:min-h-[240px] lg:flex-1 lg:overflow-y-auto lg:overflow-x-hidden"
        >
            <div class="mb-2 flex items-center justify-between">
                <p class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">{{ t('Cart') }}</p>
                <div v-if="form.lines.length > 0" class="flex items-center">
                    <button
                        type="button"
                        class="flex h-7 cursor-pointer items-center gap-1 px-2 text-xs font-semibold text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        :title="t('Preview and print an estimate of this bill - nothing is saved')"
                        @click="emit('estimate')"
                    >
                        <FileText class="h-3.5 w-3.5" /> {{ t('Estimate') }}
                    </button>
                    <button
                        type="button"
                        class="h-7 cursor-pointer px-2 text-xs font-semibold text-text-muted hover:text-danger focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        @click="emit('clear-cart')"
                    >
                        {{ t('Clear cart') }}
                    </button>
                </div>
            </div>
            <div v-if="form.lines.length === 0" class="flex flex-col items-center gap-1 py-6 text-center">
                <ScanBarcode class="h-8 w-8 text-text-faint" />
                <p class="text-sm font-semibold text-text-base">{{ t('Scan or search an item to start a sale') }}</p>
                <p class="text-xs text-text-faint">{{ t('Tap an item tile, press') }} <kbd class="font-mono">F2</kbd> {{ t('to search or') }} <kbd class="font-mono">F7</kbd> {{ t('to scan a barcode.') }}</p>
            </div>
            <div v-for="(line, index) in form.lines" :key="index" class="mb-1.5 flex flex-col gap-1.5 border-[1.5px] border-border bg-white p-2 last:mb-0">
                <div class="flex items-center gap-2">
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <p class="min-w-0 truncate text-sm font-semibold text-text-strong">
                            {{ itemsById[line.item_id]?.name ?? t('Item') }}
                        </p>
                        <Badge :variant="itemsById[line.item_id]?.is_vatable ? 'tax' : 'free'" class="shrink-0">
                            {{ t(itemsById[line.item_id]?.is_vatable ? 'TAX' : 'VAT-FREE') }}
                        </Badge>
                    </div>
                    <Tooltip :label="t('Split to new cart')">
                        <button
                            type="button"
                            class="flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center text-text-muted hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                            :aria-label="t('Split this item to a new cart')"
                            @click="emit('split-line', index)"
                        >
                            <SplitSquareHorizontal class="h-4 w-4" />
                        </button>
                    </Tooltip>
                    <Tooltip :label="t('Remove this item')">
                        <button
                            type="button"
                            class="flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center text-text-muted hover:text-danger focus-visible:outline-2 focus-visible:outline-primary"
                            :aria-label="t('Remove this item from the cart')"
                            @click="emit('remove-line', index)"
                        >
                            <X class="h-4 w-4" />
                        </button>
                    </Tooltip>
                </div>
                <p v-if="form.errors[`lines.${index}.item_id`]" class="text-xs text-danger">
                    {{ form.errors[`lines.${index}.item_id`] }}
                </p>
                <div class="pos-line-inputs flex items-end gap-1.5">
                    <div class="min-w-0 flex-[1.5]">
                        <span class="mb-0.5 block truncate text-[10px] leading-3 font-semibold text-text-muted">{{ t('Qty') }}</span>
                        <div class="flex items-stretch border-[1.5px] border-border bg-white focus-within:border-primary">
                            <button
                                type="button"
                                class="flex h-8 w-7 shrink-0 cursor-pointer items-center justify-center bg-bg-subtle text-text-muted hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                                :aria-label="t('Decrease quantity')"
                                :title="t('Decrease quantity')"
                                @click="emit('decrement-qty', index)"
                            >
                                <Minus class="h-4 w-4" />
                            </button>
                            <Input
                                v-model="line.quantity"
                                type="number"
                                min="0"
                                step="0.0001"
                                placeholder="0"
                                :aria-label="t('Quantity')"
                                class="!h-8 min-w-0 flex-1 !border-0 !bg-white px-1 text-center text-xs tabular-nums !shadow-none !outline-none"
                                @blur="emit('warn-overstock', line.item_id)"
                            />
                            <button
                                type="button"
                                class="flex h-8 w-7 shrink-0 cursor-pointer items-center justify-center bg-bg-subtle text-text-muted hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                                :aria-label="t('Increase quantity')"
                                :title="t('Increase quantity')"
                                @click="emit('increment-qty', index)"
                            >
                                <Plus class="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                    <div class="min-w-0 flex-1" :data-rate-index="index">
                        <span class="mb-0.5 block truncate text-[10px] leading-3 font-semibold text-text-muted">{{ t('Rate') }}</span>
                        <Input
                            v-model="line.rate"
                            type="number"
                            min="0"
                            step="0.0001"
                            placeholder="0.00"
                            :aria-label="t('Rate')"
                            :class="isRateMissing(line) ? '!h-8 !border-danger px-1 text-center text-xs tabular-nums' : '!h-8 px-1 text-center text-xs tabular-nums'"
                        />
                    </div>
                    <div class="min-w-0 flex-[1.3]">
                        <span class="mb-0.5 block truncate text-[10px] leading-3 font-semibold text-text-muted">{{ t('Discount') }}</span>
                        <div class="flex items-stretch border-[1.5px] border-border bg-white focus-within:border-primary">
                            <Input
                                v-model="line.discount"
                                type="number"
                                min="0"
                                :max="line.discountType === 'percent' ? 100 : undefined"
                                placeholder="0"
                                :aria-label="t('Line discount')"
                                class="!h-8 min-w-0 flex-1 !border-0 !bg-white px-1 text-center text-xs tabular-nums !shadow-none !outline-none"
                            />
                            <button
                                type="button"
                                class="flex h-8 w-7 shrink-0 cursor-pointer items-center justify-center bg-bg-subtle text-xs font-bold text-text-muted hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                                :title="t('Click to switch between % and Rs discount')"
                                :aria-label="t(line.discountType === 'percent' ? 'Discount type: percent. Click to switch' : 'Discount type: rupees. Click to switch')"
                                @click="emit('toggle-discount-type', index)"
                            >
                                {{ line.discountType === 'percent' ? '%' : 'Rs' }}
                            </button>
                        </div>
                    </div>
                    <!-- Bonus units move stock and are never billed, so
                         the bill total ignores them. -->
                    <div class="min-w-0 flex-1">
                        <span class="mb-0.5 block truncate text-[10px] leading-3 font-semibold text-text-muted">{{ t('Free qty') }}</span>
                        <Input
                            v-model="line.bonus_quantity"
                            type="number"
                            min="0"
                            step="0.0001"
                            placeholder="0"
                            :aria-label="t('Free quantity')"
                            :title="t('Free quantity given with this line (units, not an amount) - moves stock, never billed')"
                            class="!h-8 px-1 text-center text-xs tabular-nums"
                            @blur="emit('warn-overstock', line.item_id)"
                        />
                    </div>
                </div>
                <p v-if="form.errors[`lines.${index}.bonus_quantity`]" class="text-xs text-danger">
                    {{ form.errors[`lines.${index}.bonus_quantity`] }}
                </p>
            </div>
        </Card>
    </div>
</template>

<style scoped>
/* The browser's number spinners eat ~16px of every field; the cart has its own steppers. */
.pos-line-inputs :deep(input[type='number']) {
    -moz-appearance: textfield;
    appearance: textfield;
}

.pos-line-inputs :deep(input[type='number']::-webkit-inner-spin-button),
.pos-line-inputs :deep(input[type='number']::-webkit-outer-spin-button) {
    margin: 0;
    -webkit-appearance: none;
}
</style>
