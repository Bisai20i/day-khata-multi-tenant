<script setup>
import { computed } from 'vue';
import TrialBalanceRow from '@/components/accounting/TrialBalanceRow.vue';
import { groupKey, subgroupKey } from '@/lib/incomeStatementTree.js';

/**
 * One trial balance head (Assets, Liabilities ...) laid out as
 * Head -> Group -> Sub-group -> Ledger, with a bold "<name> Total" line after
 * every sub-group and group that has accounts and a "Total <head>" line.
 *
 * Groups and sub-groups that have children are click-to-expand: closed, the one
 * line carries the node's figures; open, it shows its children and the existing
 * "<name> Total" line. The head heading and "Total <head>" line are always shown,
 * and nodes the server pruned (Level = Group / Sub group) stay single lines.
 *
 * - `head`: { name, totals, by_branch, groups[] { name, totals, by_branch,
 *   accounts[], subgroups[] { name, totals, by_branch, accounts[] } } }; every
 *   account carries the six figures and `by_branch`.
 * - `columns`: by-branch columns; `hasBranchColumns` guards the extra cells.
 * - `expanded`: open node keys (see lib/incomeStatementTree.js, keyed by head
 *   name); the parent owns it and `toggle` emits the key to flip.
 */
const props = defineProps({
    head: { type: Object, required: true },
    columns: { type: Array, default: () => [] },
    hasBranchColumns: { type: Boolean, default: false },
    canLedger: { type: Boolean, default: false },
    fiscalYearId: { type: [Number, null], default: null },
    from: { type: [String, null], default: null },
    to: { type: [String, null], default: null },
    // Branch scope query string (no leading "?") appended to ledger links.
    ledgerQuery: { type: String, default: '' },
    expanded: { type: Array, default: () => [] },
});

const emit = defineEmits(['toggle']);

const openKeys = computed(() => new Set(props.expanded));

function isOpen(key) {
    return openKeys.value.has(key);
}

function subgroupHasAccounts(subgroup) {
    return (subgroup.accounts ?? []).length > 0;
}

function groupHasAccounts(group) {
    return (group.accounts ?? []).length > 0 || (group.subgroups ?? []).some(subgroupHasAccounts);
}

// The server prunes children at the Group and Sub group levels. A node left with
// no children is one line carrying its own figures (no heading + total pair).
function isSummaryLine(node) {
    return (node.accounts ?? []).length === 0 && (node.subgroups ?? []).length === 0 && Boolean(node.totals);
}

function groupHasTotal(group) {
    return groupHasAccounts(group) || (group.subgroups ?? []).length > 0;
}

// A non-summary node with accounts and/or sub-groups can be opened and closed.
function isToggleable(node) {
    return (node.accounts ?? []).length > 0 || (node.subgroups ?? []).length > 0;
}

// Children and the trailing total show when open, or when the node has nothing to toggle.
function showsChildren(node, key) {
    return !isToggleable(node) || isOpen(key);
}

function cellColumns() {
    return props.hasBranchColumns ? props.columns : [];
}

function accountKey(account) {
    return `acc-${account.id ?? 'x'}-${account.name}`;
}
</script>

<template>
    <div class="divide-y divide-border">
        <TrialBalanceRow :label="head.name" variant="heading" :level="0" />
        <template v-for="group in head.groups ?? []" :key="group.name">
            <TrialBalanceRow
                v-if="isSummaryLine(group)"
                :label="group.name"
                variant="total"
                :level="1"
                :totals="group.totals"
                :values="group.by_branch"
                :columns="cellColumns()"
            />
            <template v-else>
                <TrialBalanceRow
                    v-if="isToggleable(group)"
                    :label="group.name"
                    variant="group"
                    :level="1"
                    :open="isOpen(groupKey(head.name, group))"
                    :totals="group.totals"
                    :values="group.by_branch"
                    :columns="cellColumns()"
                    @toggle="emit('toggle', groupKey(head.name, group))"
                />
                <TrialBalanceRow v-else :label="group.name" variant="heading" :level="1" aligned />
                <template v-if="showsChildren(group, groupKey(head.name, group))">
                    <TrialBalanceRow
                        v-for="account in group.accounts"
                        :key="accountKey(account)"
                        :account="account"
                        :level="2"
                        :columns="cellColumns()"
                        :can-ledger="canLedger"
                        :fiscal-year-id="fiscalYearId"
                        :from="from"
                        :to="to"
                        :ledger-query="ledgerQuery"
                    />
                    <template v-for="subgroup in group.subgroups" :key="subgroup.name">
                        <TrialBalanceRow
                            v-if="isSummaryLine(subgroup)"
                            :label="subgroup.name"
                            variant="total"
                            :level="2"
                            :totals="subgroup.totals"
                            :values="subgroup.by_branch"
                            :columns="cellColumns()"
                        />
                        <template v-else>
                            <TrialBalanceRow
                                v-if="isToggleable(subgroup)"
                                :label="subgroup.name"
                                variant="group"
                                :level="2"
                                :open="isOpen(subgroupKey(head.name, group, subgroup))"
                                :totals="subgroup.totals"
                                :values="subgroup.by_branch"
                                :columns="cellColumns()"
                                @toggle="emit('toggle', subgroupKey(head.name, group, subgroup))"
                            />
                            <TrialBalanceRow v-else :label="subgroup.name" variant="heading" :level="2" aligned />
                            <template v-if="showsChildren(subgroup, subgroupKey(head.name, group, subgroup))">
                                <TrialBalanceRow
                                    v-for="account in subgroup.accounts"
                                    :key="accountKey(account)"
                                    :account="account"
                                    :level="3"
                                    :columns="cellColumns()"
                                    :can-ledger="canLedger"
                                    :fiscal-year-id="fiscalYearId"
                                    :from="from"
                                    :to="to"
                                    :ledger-query="ledgerQuery"
                                />
                                <TrialBalanceRow
                                    v-if="subgroupHasAccounts(subgroup)"
                                    :label="`${subgroup.name} Total`"
                                    variant="total"
                                    :level="2"
                                    :totals="subgroup.totals"
                                    :values="subgroup.by_branch"
                                    :columns="cellColumns()"
                                />
                            </template>
                        </template>
                    </template>
                    <TrialBalanceRow
                        v-if="groupHasTotal(group)"
                        :label="`${group.name} Total`"
                        variant="total"
                        :level="1"
                        :totals="group.totals"
                        :values="group.by_branch"
                        :columns="cellColumns()"
                    />
                </template>
            </template>
        </template>
        <TrialBalanceRow
            v-if="(head.groups ?? []).some((group) => groupHasTotal(group) || isSummaryLine(group))"
            :label="`Total ${head.name}`"
            variant="total"
            :level="0"
            :totals="head.totals"
            :values="head.by_branch"
            :columns="cellColumns()"
        />
    </div>
</template>
