<script setup>
import { Plus, X } from '@lucide/vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Select from '@/components/ui/Select.vue';
import Combobox from '@/components/ui/Combobox.vue';
import InfoTip from '@/components/ui/InfoTip.vue';
import Label from '@/components/ui/Label.vue';

// The account lines of a capital / service bill, laid out like
// PurchaseCreateLinesTable (counted "On this bill" heading, uppercase column
// heads, right-aligned amounts). A capital bill has no items, units or stock,
// so there is no staging row: a line is an account plus an amount, edited in
// place, and a "capital" line may optionally register a tracked fixed asset.
// `lines` and `errors` are the parent form's own, edited in place.
defineProps({
    lines: { type: Array, default: () => [] },
    errors: { type: Object, default: () => ({}) },
    // 'capital' unlocks the "Register as a fixed asset" sub-form per line.
    purchaseType: { type: String, default: 'capital' },
    accountOptions: { type: Array, default: () => [] },
    depreciationCategoryOptions: { type: Array, default: () => [] },
    depreciationMethodOptions: { type: Array, default: () => [] },
});

defineEmits(['add', 'remove']);

const LINE_GRID = '1fr 130px 90px 1fr 28px';
</script>

<template>
    <div>
        <div class="mb-3 flex items-center gap-1.5">
            <span class="text-[10px] font-bold tracking-[.8px] text-text-muted uppercase">On this bill</span>
            <span class="bg-primary-tint px-2 py-0.5 text-[11px] font-bold text-primary">{{ lines.length }}</span>
        </div>

        <!-- Scrolls sideways on a narrow screen instead of crushing the columns. -->
        <div class="-mx-1 overflow-x-auto px-1">
            <div class="min-w-[640px]">
                <div class="mb-2 grid gap-2 text-[10px] font-bold tracking-[.8px] text-text-muted uppercase" :style="{ gridTemplateColumns: LINE_GRID }">
                    <span>Account</span>
                    <span class="text-right">Amount (Rs.)</span>
                    <span>VAT</span>
                    <span>Narration</span>
                    <span class="sr-only">Remove</span>
                </div>

                <div v-for="(line, index) in lines" :key="index" class="mb-2">
                    <div class="grid items-start gap-2" :style="{ gridTemplateColumns: LINE_GRID }">
                        <div>
                            <Combobox
                                :model-value="line.account_id"
                                :options="accountOptions"
                                placeholder="Select account"
                                :aria-label="`Account for line ${index + 1}`"
                                :aria-describedby="errors[`lines.${index}.account_id`] ? `cp-line-${index}-account-error` : undefined"
                                @update:model-value="(v) => (line.account_id = v)"
                            />
                            <p v-if="errors[`lines.${index}.account_id`]" :id="`cp-line-${index}-account-error`" class="mt-1 text-xs text-danger" role="alert">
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
                                :aria-describedby="errors[`lines.${index}.amount`] ? `cp-line-${index}-amount-error` : undefined"
                            />
                            <p v-if="errors[`lines.${index}.amount`]" :id="`cp-line-${index}-amount-error`" class="mt-1 text-xs text-danger" role="alert">
                                {{ errors[`lines.${index}.amount`] }}
                            </p>
                        </div>
                        <label class="flex h-9 items-center gap-1.5 text-xs text-text-muted">
                            <input v-model="line.vatable" type="checkbox" class="size-4 border-[1.5px] border-border" :aria-label="`Taxable for line ${index + 1}`" />
                            Taxable
                        </label>
                        <div>
                            <Input
                                v-model="line.narration"
                                type="text"
                                placeholder="Optional"
                                :aria-label="`Narration for line ${index + 1}`"
                                :aria-describedby="errors[`lines.${index}.narration`] ? `cp-line-${index}-narration-error` : undefined"
                            />
                            <p v-if="errors[`lines.${index}.narration`]" :id="`cp-line-${index}-narration-error`" class="mt-1 text-xs text-danger" role="alert">
                                {{ errors[`lines.${index}.narration`] }}
                            </p>
                        </div>
                        <button
                            v-if="lines.length > 1"
                            type="button"
                            class="mt-2 flex h-7 w-7 items-center justify-center text-text-muted transition-colors duration-150 hover:text-danger"
                            :aria-label="`Remove line ${index + 1} from bill`"
                            :title="`Remove line ${index + 1}`"
                            @click="$emit('remove', index)"
                        >
                            <X class="h-3.5 w-3.5" />
                        </button>
                    </div>

                    <!-- Asset register (item 5): a "capital" line may optionally create its
                         own tracked, depreciating FixedAsset using this line's cost and date. -->
                    <div v-if="purchaseType === 'capital'" class="mt-1.5 pl-1">
                        <div class="flex items-center gap-1">
                            <label class="flex cursor-pointer items-center gap-2 text-xs text-text-muted">
                                <input v-model="line.create_asset" type="checkbox" class="size-4 border-[1.5px] border-border" :aria-label="`Register line ${index + 1} as a fixed asset`" />
                                <span class="font-semibold text-text-base">Register as a fixed asset</span>
                            </label>
                            <InfoTip text="The account for this line must be filed under &quot;Fixed Assets&quot;." />
                        </div>

                        <div v-if="line.create_asset" class="mt-2 grid grid-cols-1 gap-3 border-[1.5px] border-border bg-bg-subtle p-3 sm:grid-cols-4">
                            <div>
                                <Label :for="`cp-line-${index}-asset-name`" class="mb-1">Asset name <span class="text-danger" aria-hidden="true">*</span></Label>
                                <Input
                                    :id="`cp-line-${index}-asset-name`"
                                    v-model="line.asset_name"
                                    type="text"
                                    placeholder="e.g. Delivery van"
                                    required
                                    :aria-describedby="errors[`lines.${index}.asset_name`] ? `cp-line-${index}-asset-name-error` : undefined"
                                />
                                <p v-if="errors[`lines.${index}.asset_name`]" :id="`cp-line-${index}-asset-name-error`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ errors[`lines.${index}.asset_name`] }}
                                </p>
                            </div>
                            <div>
                                <Label :for="`cp-line-${index}-category`" class="mb-1">Category <span class="text-danger" aria-hidden="true">*</span></Label>
                                <Select
                                    :id="`cp-line-${index}-category`"
                                    :model-value="line.depreciation_category"
                                    :options="depreciationCategoryOptions"
                                    placeholder="Pool"
                                    :aria-describedby="errors[`lines.${index}.depreciation_category`] ? `cp-line-${index}-category-error` : undefined"
                                    @update:model-value="(v) => (line.depreciation_category = v)"
                                />
                                <p v-if="errors[`lines.${index}.depreciation_category`]" :id="`cp-line-${index}-category-error`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ errors[`lines.${index}.depreciation_category`] }}
                                </p>
                            </div>
                            <div>
                                <Label :for="`cp-line-${index}-method`" class="mb-1">Method <span class="text-danger" aria-hidden="true">*</span></Label>
                                <Select
                                    :id="`cp-line-${index}-method`"
                                    :model-value="line.depreciation_method"
                                    :options="depreciationMethodOptions"
                                    placeholder="Method"
                                    :aria-describedby="errors[`lines.${index}.depreciation_method`] ? `cp-line-${index}-method-error` : undefined"
                                    @update:model-value="(v) => (line.depreciation_method = v)"
                                />
                                <p v-if="errors[`lines.${index}.depreciation_method`]" :id="`cp-line-${index}-method-error`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ errors[`lines.${index}.depreciation_method`] }}
                                </p>
                            </div>
                            <div>
                                <Label :for="`cp-line-${index}-rate`" class="mb-1">Rate (%) <span class="text-danger" aria-hidden="true">*</span></Label>
                                <Input
                                    :id="`cp-line-${index}-rate`"
                                    v-model="line.depreciation_rate"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    inputmode="decimal"
                                    required
                                    :aria-describedby="errors[`lines.${index}.depreciation_rate`] ? `cp-line-${index}-rate-error` : undefined"
                                />
                                <p v-if="errors[`lines.${index}.depreciation_rate`]" :id="`cp-line-${index}-rate-error`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ errors[`lines.${index}.depreciation_rate`] }}
                                </p>
                            </div>
                            <div class="sm:col-span-2">
                                <Label :for="`cp-line-${index}-salvage`" class="mb-1">Salvage value</Label>
                                <Input
                                    :id="`cp-line-${index}-salvage`"
                                    v-model="line.salvage_value"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    inputmode="decimal"
                                    placeholder="0.00"
                                    :aria-describedby="errors[`lines.${index}.salvage_value`] ? `cp-line-${index}-salvage-error` : undefined"
                                />
                                <p v-if="errors[`lines.${index}.salvage_value`]" :id="`cp-line-${index}-salvage-error`" class="mt-1 text-xs text-danger" role="alert">
                                    {{ errors[`lines.${index}.salvage_value`] }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <Button variant="secondary" tone="purple" type="button" class="mt-1" @click="$emit('add')">
            <Plus class="h-3.5 w-3.5" aria-hidden="true" /> Add another row
        </Button>
    </div>
</template>
