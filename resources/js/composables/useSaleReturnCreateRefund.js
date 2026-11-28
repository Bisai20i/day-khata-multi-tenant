import { computed } from 'vue';
import { addMoney, formatMoney, moneyEquals, parseMoney } from '@/lib/money';

/**
 * The optional cash+bank split refund of a sales return, shared by both shapes.
 * `refundDue` is a computed exact-decimal string: the amount postRefund() splits.
 */
export function useSaleReturnCreateRefund(props, form, refundDue) {
    const refundAccountOptions = computed(() =>
        props.refundAccounts.map((account) => ({
            value: account.id,
            label: account.code ? `${account.code} - ${account.name}` : account.name,
        })),
    );

    const hasRefundSplit = computed(
        () => String(form.refund_cash_amount).trim() !== '' || String(form.refund_bank_amount).trim() !== '',
    );

    /**
     * The cash+bank split must cover the refund due exactly, with neither leg
     * negative (C3's assertExactSplit, mirrored here so the form says so before
     * the round trip). Leaving both boxes blank is not a split at all: the
     * chosen account then refunds the whole amount, exactly as before.
     */
    const refundSplitError = computed(() => {
        if (!hasRefundSplit.value) {
            return null;
        }

        const cash = parseMoney(String(form.refund_cash_amount).trim() === '' ? '0' : form.refund_cash_amount);
        const bank = parseMoney(String(form.refund_bank_amount).trim() === '' ? '0' : form.refund_bank_amount);

        if (!cash.ok || !bank.ok) {
            return 'Enter refund amounts with at most 2 decimals.';
        }

        if (cash.value.startsWith('-') || bank.value.startsWith('-')) {
            return 'A refund amount cannot be negative.';
        }

        if (!moneyEquals(addMoney(cash.value, bank.value), refundDue.value)) {
            return `Cash and bank must add up to the refund due, ${formatMoney(refundDue.value)}.`;
        }

        if (!moneyEquals(bank.value, '0.00') && !form.refund_account_id) {
            return 'Choose the bank account the bank portion is paid out of.';
        }

        return null;
    });

    /**
     * Both shapes send the same optional refund split; blanks stay blank so the
     * server reads them as "not given" rather than as a zero.
     */
    function refundPayload(data) {
        return {
            refund_account_id: data.refund_account_id || null,
            refund_cash_amount: String(data.refund_cash_amount).trim() === '' ? null : String(data.refund_cash_amount).trim(),
            refund_bank_amount: String(data.refund_bank_amount).trim() === '' ? null : String(data.refund_bank_amount).trim(),
        };
    }

    return { refundAccountOptions, hasRefundSplit, refundSplitError, refundPayload };
}
