<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { formatMoney } from '@/lib/money.js';
import BranchReportCells from '@/components/branch/BranchReportCells.vue';

/**
 * One line of the balance sheet: a head / group / sub-group heading (no
 * amount), a ledger account row, or a bold "<name> Total" line.
 *
 * - `variant`: 'heading' (label only), 'account' (label + amount, linked to the
 *   ledger when `account.id` is set and `canLedger`), 'total' (bold amount).
 * - A synthetic account (`account.synthetic`, no id) is shown like a ledger without a link.
 * - 'group': a click-to-expand group / sub-group row. It shows a chevron and
 *   the label, and (only while closed, `open` false) its total `amount` and
 *   per-branch `values`, since the open state is followed by a "<name> Total"
 *   row. Clicking it, or Enter / Space, emits `toggle`; the parent owns the state.
 * - `level`: 0-4, the indent step (static classes so Tailwind keeps them).
 * - `amount` / `values`: the signed statement-side amount and the per-branch
 *   map ({ "<branchId>": decimal string }); `columns` empty keeps the plain line.
 */
const props = defineProps({
    label: { type: String, default: '' },
    account: { type: [Object, null], default: null },
    variant: { type: String, default: 'account' },
    level: { type: Number, default: 0 },
    amount: { type: String, default: '0.00' },
    values: { type: [Object, null], default: null },
    columns: { type: Array, default: () => [] },
    canLedger: { type: Boolean, default: false },
    fiscalYearId: { type: [Number, null], default: null },
    to: { type: [String, null], default: null },
    // Branch query string (no leading "?") appended to the ledger link.
    branchQuery: { type: String, default: '' },
    // 'group' variant only: whether its children are shown.
    open: { type: Boolean, default: false },
    // 'heading' variant only: a group / sub-group with nothing to open. Its label is nudged right by
    // the chevron's width so it still lines up with the toggle rows beside it.
    aligned: { type: Boolean, default: false },
});

const emit = defineEmits(['toggle']);

const INDENTS = ['pl-1', 'pl-4', 'pl-8', 'pl-12', 'pl-16'];

const isGroup = computed(() => props.variant === 'group');

const lineClass = computed(() => {
    const indent = INDENTS[Math.max(0, Math.min(props.level, INDENTS.length - 1))];
    const weight =
        props.variant === 'total'
            ? 'font-bold text-text-strong'
            : props.variant === 'heading' || isGroup.value
              ? 'font-semibold text-text-base'
              : 'text-text-base';
    const toggle = isGroup.value ? ' cursor-pointer hover:bg-bg-muted focus-visible:bg-bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary' : '';

    return `${indent} ${weight}${toggle}`;
});

// The amount cell: every variant but a label-only heading, and an open group (its Total row follows).
const showAmount = computed(() => props.variant !== 'heading' && !(isGroup.value && props.open));

function onToggle() {
    if (isGroup.value) {
        emit('toggle');
    }
}

// Only a group row reacts; an account row's ledger link must keep its own Enter behaviour.
function onToggleKey(event) {
    if (isGroup.value) {
        event.preventDefault();
        emit('toggle');
    }
}

// The synthetic Current Year Profit / (Loss) row has no id, so it never links to a ledger.
const ledgerUrl = computed(() =>
    props.account?.id && !props.account.synthetic && props.canLedger
        ? `/reports/ledger?account_id=${props.account.id}&fiscal_year_id=${props.fiscalYearId ?? ''}&to=${props.to ?? ''}${props.branchQuery ? `&${props.branchQuery}` : ''}`
        : null,
);
</script>

<template>
    <div
        class="flex items-center py-1 pr-1 text-[13px]"
        :class="lineClass"
        :role="isGroup ? 'button' : undefined"
        :tabindex="isGroup ? 0 : undefined"
        :aria-expanded="isGroup ? open : undefined"
        @click="onToggle"
        @keydown.enter="onToggleKey"
        @keydown.space="onToggleKey"
    >
        <div class="min-w-0 flex-1 break-words pr-2">
            <span v-if="isGroup" class="flex items-center" :class="level === 0 ? 'gap-0' : 'gap-1'">
                <component :is="open ? ChevronDown : ChevronRight" class="size-3 shrink-0 text-text-muted" />
                {{ label }}
            </span>
            <template v-else-if="account">
                <Link v-if="ledgerUrl" :href="ledgerUrl" class="text-primary hover:underline">{{ account.name }}</Link>
                <template v-else>{{ account.name }}</template>
            </template>
            <span v-else :class="aligned ? (level === 0 ? 'ml-3' : 'ml-4') : undefined">{{ label }}</span>
        </div>
        <template v-if="showAmount">
            <div class="text-right tabular-nums" :class="columns.length > 0 ? 'w-32' : 'w-28'">{{ formatMoney(account?.amount ?? amount) }}</div>
            <BranchReportCells v-if="columns.length > 0" :columns="columns" :values="account?.by_branch ?? values" cell-class="w-32" />
        </template>
    </div>
</template>
