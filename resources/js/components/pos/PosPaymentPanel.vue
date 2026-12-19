<script setup>
import { computed, ref } from 'vue';
import { ChevronDown, ChevronUp, CirclePause } from '@lucide/vue';
import Card from '@/components/ui/Card.vue';
import Button from '@/components/ui/Button.vue';
import Input from '@/components/ui/Input.vue';
import Combobox from '@/components/ui/Combobox.vue';
import Label from '@/components/ui/Label.vue';
import RoundOffField from '@/components/ui/RoundOffField.vue';
import { addMoney, formatMoney, isZeroMoney, subtractMoney } from '@/lib/money';
import { usePermissions } from '@/composables/usePermissions';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

const t = useSalesEntryLabels();
/**
 * Payment area, bottom half of the POS right-hand side: payment grid with
 * quick-pay buttons, advanced options, totals summary and the sticky
 * Hold / Save / Save & Print footer. Presentational only - `Sales/Pos.vue`
 * owns the form, totals and sale submission; this component reads them via
 * props and emits `quick-pay-*`, `toggle-header-discount-type`, `hold` and
 * `complete` (with 'save' or 'print'). The root uses `display: contents` so
 * the sticky footer still sticks inside the `.pos-right` scroll column.
 */
const props = defineProps({
    form: { type: Object, required: true },
    totals: { type: Object, default: null },
    previewError: { type: String, default: null },
    settlementDue: { type: String, default: null },
    resolvedPaymentMode: { type: String, default: '' },
    paymentBalanced: { type: Boolean, default: false },
    showBankAccountField: { type: Boolean, default: false },
    hasDue: { type: Boolean, default: false },
    hasChange: { type: Boolean, default: false },
    dueAmount: { type: String, default: '0.00' },
    changeAmount: { type: String, default: '0.00' },
    bankAccountOptions: { type: Array, default: () => [] },
    tdsAccountOptions: { type: Array, default: () => [] },
    storeOptions: { type: Array, default: () => [] },
    // The terminal's branch picker (usePosBranch); renders nothing unless
    // the company runs several branches and the user may pick.
    branchOptions: { type: Array, default: () => [] },
    submitBlockedReason: { type: String, default: '' },
    canSubmit: { type: Boolean, default: false },
    // Round Off (usePosTotals): the box only renders while the tenant has it on.
    roundOffEnabled: { type: Boolean, default: false },
    roundOffPrecision: { type: String, default: '1' },
    totalBeforeRoundOff: { type: String, default: null },
});

const emit = defineEmits([
    'quick-pay-full-cash',
    'quick-pay-full-bank',
    'quick-pay-reset',
    'toggle-header-discount-type',
    'hold',
    'complete',
]);

const branchId = defineModel('branchId', { type: [Number, null], default: null });

const showAdvanced = ref(false);

// The Round Off the grand total carries, for its own totals row; null when
// it moves nothing or the box is unreadable (totalBeforeRoundOff null).
const roundOffAmount = computed(() => {
    if (!props.roundOffEnabled || !props.totals || props.totalBeforeRoundOff === null) return null;
    const amount = subtractMoney(props.totals.total, props.totalBeforeRoundOff);

    return isZeroMoney(amount) ? null : amount;
});

// Save & Print opens GET /sales/{sale}/print (sales.print); hidden without it.
const { can } = usePermissions();
</script>

<template>
    <div class="contents">
        <!-- Payment -->
        <Card variant="panel" class="-mt-3 shrink-0">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-1.5">
                <div class="flex items-center gap-2">
                    <p class="text-xs font-bold tracking-[.8px] text-text-muted uppercase">{{ t('Payment') }}</p>
                    <button
                        type="button"
                        class="flex h-6 cursor-pointer items-center gap-0.5 text-[11px] font-semibold text-primary focus-visible:outline-2 focus-visible:outline-primary"
                        :aria-expanded="showAdvanced"
                        @click="showAdvanced = !showAdvanced"
                    >
                        {{ t('More options') }}
                        <component :is="showAdvanced ? ChevronUp : ChevronDown" class="h-3.5 w-3.5" />
                    </button>
                </div>
                <div class="flex flex-wrap gap-1.5" role="group" :aria-label="t('Quick payment')">
                    <Button variant="secondary" tone="blue" type="button" class="h-6 cursor-pointer !px-2 !text-[11px]" @click="emit('quick-pay-full-cash')">
                        {{ t('Full Cash') }}
                    </Button>
                    <Button variant="secondary" tone="purple" type="button" class="h-6 cursor-pointer !px-2 !text-[11px]" @click="emit('quick-pay-full-bank')">
                        {{ t('Full Bank') }}
                    </Button>
                    <Button variant="secondary" tone="danger" type="button" class="h-6 cursor-pointer !px-2 !text-[11px]" @click="emit('quick-pay-reset')">
                        {{ t('Reset') }}
                    </Button>
                </div>
            </div>

            <p v-if="form.errors.branch_id" class="mb-2 text-sm text-danger" role="alert">{{ form.errors.branch_id }}</p>

            <!-- Legacy's fixed 2x2 layout: Cash | Bank / Note | Bank account -->
            <div class="pos-pay-fields grid gap-2.5">
                <div>
                    <Label class="mb-1">{{ t('Cash Paid') }}</Label>
                    <Input v-model="form.cash_amount" type="number" min="0" step="0.01" placeholder="0.00" class="!h-8" />
                </div>
                <div>
                    <Label class="mb-1">{{ t('Bank / QR Paid') }}</Label>
                    <Input v-model="form.bank_amount" type="number" min="0" step="0.01" placeholder="0.00" class="!h-8" />
                </div>
                <div v-if="showBankAccountField" class="col-span-2">
                    <Label class="mb-1">{{ t('Bank account') }}</Label>
                    <Combobox
                        :model-value="form.bank_account_id"
                        :options="bankAccountOptions"
                        :placeholder="t('Select bank account')"
                        @update:model-value="(v) => (form.bank_account_id = v)"
                    />
                    <p v-if="bankAccountOptions.length === 0" class="mt-1 text-xs text-amber-600">{{ t('No bank accounts found. Create a bank account under Chart of Accounts.') }}</p>
                </div>
            </div>
            <p v-if="form.errors.bank_account_id" class="mt-1 text-sm text-danger">{{ form.errors.bank_account_id }}</p>

            <!-- Discount on the whole bill: always visible (was hidden under More options). -->
            <div class="mt-2.5">
                <Label class="mb-1">{{ t('Discount on whole bill') }}</Label>
                <div class="flex gap-1.5">
                    <Input
                        v-model="form.discount"
                        type="number"
                        min="0"
                        :max="form.discount_type === 'percent' ? 100 : undefined"
                        :placeholder="form.discount_type === 'percent' ? '%' : '0.00'"
                        class="!h-8"
                    />
                    <button
                        type="button"
                        class="flex h-8 w-9 shrink-0 cursor-pointer items-center justify-center border-[1.5px] border-border bg-bg-subtle text-xs font-bold text-text-muted hover:border-primary hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                        :title="t('Click to switch between % and Rs discount')"
                        :aria-label="t(form.discount_type === 'percent' ? 'Discount type: percent. Click to switch' : 'Discount type: rupees. Click to switch')"
                        @click="emit('toggle-header-discount-type')"
                    >
                        {{ form.discount_type === 'percent' ? '%' : 'Rs' }}
                    </button>
                </div>
                <p v-if="form.errors.discount" class="mt-1 text-sm text-danger">{{ form.errors.discount }}</p>
            </div>

            <!-- Round Off: same box and Suggested chip as the sales entry form. -->
            <div v-if="roundOffEnabled" class="mt-2.5">
                <RoundOffField
                    :tr="t"
                    id="pos_round_off"
                    :model-value="form.round_off"
                    :total-before-round-off="totalBeforeRoundOff"
                    :precision="roundOffPrecision"
                    :error="form.errors.round_off"
                    @update:model-value="(v) => (form.round_off = v)"
                />
            </div>

            <p v-if="resolvedPaymentMode === 'partial' && !paymentBalanced" class="mt-1 text-xs font-semibold text-danger">
                {{ t('Cash + bank must add up to exactly {amount} for a split payment.', { amount: settlementDue ? formatMoney(settlementDue) : '-' }) }}
            </p>

            <!-- Fields legacy never had at all (store,
                 TDS, chalani number) stay tucked away here - Date moved
                 to the always-visible top bar since legacy shows it
                 there and it's required to submit. -->
            <div v-if="showAdvanced" class="mt-3 flex flex-col gap-3 border-t border-border pt-3">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <Label class="mb-1">{{ t('Store') }}</Label>
                        <Combobox
                            :model-value="form.store_id"
                            :options="storeOptions"
                            :placeholder="t('Default store')"
                            @update:model-value="(v) => (form.store_id = v)"
                        />
                    </div>
                    <div>
                        <Label class="mb-1">{{ t('TDS amount') }}</Label>
                        <Input v-model="form.tds_amount" type="number" min="0" step="0.01" placeholder="0.00" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <Label class="mb-1">{{ t('TDS account') }}</Label>
                        <Combobox
                            :model-value="form.tds_account_id"
                            :options="tdsAccountOptions"
                            :placeholder="t('Optional')"
                            @update:model-value="(v) => (form.tds_account_id = v)"
                        />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <Label class="mb-1">{{ t('Chalani number') }}</Label>
                        <Input v-model="form.chalani_number" type="text" :placeholder="t('Optional')" />
                    </div>
                    <div>
                        <Label class="mb-1">{{ t('Note') }}</Label>
                        <Input v-model="form.narration" type="text" :placeholder="t('Optional')" />
                    </div>
                </div>
            </div>
        </Card>

        <!-- Totals -->
        <Card v-if="totals || previewError || form.errors.lines || form.errors.expected_total || form.errors.branch_id || form.errors.store_id" variant="panel" class="shrink-0">
            <dl v-if="totals" class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 text-[13px]" aria-live="polite">
                <dt class="text-text-muted">{{ t('Subtotal') }}</dt>
                <dd class="text-right font-medium text-text-strong tabular-nums">{{ formatMoney(addMoney(totals.vatable_subtotal, totals.non_vatable_subtotal)) }}</dd>
                <template v-if="totals.header_discount && totals.header_discount !== '0.00'">
                    <dt class="text-text-muted">{{ t('Discount') }}</dt>
                    <dd class="text-right font-medium text-text-strong tabular-nums">− {{ formatMoney(totals.header_discount) }}</dd>
                </template>
                <template v-if="Number(totals.vat_rate) > 0 || Number(totals.vat_amount) > 0">
                    <dt class="text-text-muted">{{ t('Taxable amount') }}</dt>
                    <dd class="text-right font-medium text-text-strong tabular-nums">{{ formatMoney(totals.taxable_amount) }}</dd>
                    <dt class="text-text-muted">{{ t('Non-taxable amount') }}</dt>
                    <dd class="text-right font-medium text-text-strong tabular-nums">{{ formatMoney(totals.nontaxable_amount) }}</dd>
                    <dt class="text-text-muted">{{ t('VAT') }} ({{ Number(totals.vat_rate) }}%)</dt>
                    <dd class="text-right font-medium text-text-strong tabular-nums">{{ formatMoney(totals.vat_amount) }}</dd>
                </template>
                <template v-if="roundOffAmount !== null">
                    <dt class="text-text-muted">{{ t('Round off') }}</dt>
                    <dd class="text-right font-medium text-text-strong tabular-nums">{{ (roundOffAmount[0] === '-' ? '' : '+') + formatMoney(roundOffAmount) }}</dd>
                </template>
                <dt class="pos-grand mt-1 border-t border-border pt-2">{{ t('Grand total') }}</dt>
                <dd class="pos-grand-amt mt-1 border-t border-border pt-2 text-right tabular-nums">{{ formatMoney(totals.total) }}</dd>
            </dl>
            <p v-else-if="previewError" class="text-sm font-semibold text-danger" role="alert">{{ previewError }}</p>
            <p v-else class="text-sm text-text-faint">{{ t('Totals appear once the cart has items.') }}</p>
            <p v-if="form.errors.lines" class="mt-2 text-sm text-danger">{{ form.errors.lines }}</p>
            <p v-if="form.errors.expected_total" class="mt-2 text-sm text-danger">{{ form.errors.expected_total }}</p>
            <!-- Shown here too: the picker may be hidden and the store sits
                 under More options. -->
            <p v-if="form.errors.branch_id && branchOptions.length < 2" class="mt-2 text-sm text-danger" role="alert">{{ form.errors.branch_id }}</p>
            <p v-if="form.errors.store_id" class="mt-2 text-sm text-danger" role="alert">{{ form.errors.store_id }}</p>
        </Card>

        <!-- Actions: legacy's Hold / Save / Save & Print row -->
        <div class="pos-footer sticky bottom-0 z-10 -mx-3 -mb-3 mt-3 flex shrink-0 flex-col gap-2 border-t border-border bg-white px-3 pt-3 pb-2 shadow-[0_-6px_10px_-6px_rgba(0,0,0,0.12)]">
            <div v-if="hasDue || hasChange" class="flex shrink-0 items-center justify-between px-3 py-1.5 text-sm font-bold" :class="hasDue ? 'bg-warning-bg text-warning-text' : 'bg-success-bg text-success'">
                <span>{{ t(hasDue ? 'Balance due' : 'Change to return') }}</span>
                <span>{{ formatMoney(hasDue ? dueAmount : changeAmount) }}</span>
            </div>
            <p v-if="submitBlockedReason" id="pos-submit-reason" class="sr-only" role="status">{{ submitBlockedReason }}</p>
            <div class="pos-actions grid shrink-0 gap-1.5">
                <Button variant="secondary" tone="purple" type="button" class="h-11 cursor-pointer justify-center" @click="emit('hold')">
                    <CirclePause class="h-4 w-4" /> {{ t('Hold') }} <kbd class="ml-1 font-mono text-[10px] opacity-70">F9</kbd>
                </Button>
                <Button
                    variant="secondary"
                    tone="blue"
                    type="button"
                    class="h-11 cursor-pointer justify-center"
                    :disabled="!canSubmit"
                    :loading="form.processing"
                    @click="emit('complete', 'save')"
                >
                    {{ t('Save') }}
                </Button>
                <Button
                    v-if="can('sales.print')"
                    variant="primary"
                    tone="purple"
                    type="button"
                    class="h-11 cursor-pointer justify-center"
                    :disabled="!canSubmit"
                    :loading="form.processing"
                    :aria-describedby="submitBlockedReason ? 'pos-submit-reason' : undefined"
                    @click="emit('complete', 'print')"
                >
                    {{ t('Save & Print') }} <kbd class="ml-1 font-mono text-[10px] font-normal opacity-80">F8</kbd>
                </Button>
            </div>
            <p v-if="form.processing" class="shrink-0 text-center text-xs text-text-faint" role="status">{{ t('Completing sale…') }}</p>
        </div>
    </div>
</template>

<style scoped>
.pos-pay-fields {
    grid-template-columns: 1fr 1fr;
}

.pos-grand {
    font-size: 13px;
    font-weight: 800;
    color: var(--color-text-strong);
}

.pos-grand-amt {
    font-size: 16px;
    font-weight: 800;
    color: var(--color-primary);
}

.pos-actions {
    grid-template-columns: 1fr 1fr 1.3fr;
}
</style>
