import { computed, watch } from 'vue';
import { addMoney, calculateDocument, compareMoney, moneyEquals, parseMoney, subtractMoney } from '@/lib/money';
import { normalizeRoundOff, roundOffLimitError, totalBeforeRoundOff as totalBeforeRoundOffOf } from '@/lib/roundOff';
import { useSalesEntryLabels } from '@/composables/useSalesEntryLabels';

/**
 * POS totals: one preview, identical to the server's calculator.
 *
 * Every figure on the screen comes from calculateDocument(), the exact
 * mirror of App\Support\Billing\DocumentCalculator (CONTRACTS C3/C8). The
 * audit found quick-pay filling 56.49 against a bill the server booked at
 * 56.50, leaving the drawer a paisa short on every sale (P0-8).
 *
 * Also derives the split cash/bank payment figures (due, change, resolved
 * payment mode) from those totals.
 *
 * @param {object} options
 * @param {{ invoiceSettings: object }} options.props
 * @param {object} options.form The active cart's form.
 * @param {import('vue').ComputedRef<Record<number, object>>} options.itemsById
 */
export function usePosTotals({ props, form, itemsById, activeInvoiceType = null }) {
    const t = useSalesEntryLabels();
    const isPanInvoice = computed(() => {
        if (activeInvoiceType && activeInvoiceType.value) {
            return activeInvoiceType.value === 'pan';
        }
        return props.invoiceSettings?.active_invoice_type === 'pan';
    });

    // Never editable and never sent: the server always uses the tenant's
    // configured rate, and a PAN invoice carries no VAT at all.
    const effectiveVatRate = computed(() => (isPanInvoice.value ? '0.00' : String(props.invoiceSettings.default_vat_rate ?? '0')));

    // Round Off (Settings > Round off), the same switch Sales/Create reads.
    // While it is off the box is hidden and blank is used, matching the
    // server, which forces 0 (CompanySetting::effectiveRoundOff()).
    const roundOffEnabled = computed(() => !!props.invoiceSettings?.round_off_enabled);
    const roundOffPrecision = computed(() => String(props.invoiceSettings?.round_off_precision ?? '1'));
    const effectiveRoundOff = computed(() => (roundOffEnabled.value ? normalizeRoundOff(form.round_off) : ''));

    const calculated = computed(() =>
        calculateDocument(
            form.lines.map((line) => ({
                quantity: line.quantity,
                rate: line.rate,
                discount: line.discount,
                discount_type: line.discountType === 'percent' ? 'percentage' : 'flat',
                vatable: itemsById.value[line.item_id]?.is_vatable ?? false,
                conversion_factor: 1,
            })),
            {
                vat_rate: effectiveVatRate.value,
                discount: form.discount,
                discount_type: form.discount_type === 'percent' ? 'percentage' : 'flat',
                tds_amount: form.tds_amount,
                force_non_taxable: isPanInvoice.value,
                round_off: effectiveRoundOff.value,
            },
        ),
    );

    // Over the server's +-limit: no total, so the sale cannot be completed and
    // the message shows (previewError) instead of a 422 after the click.
    const roundOffError = computed(() => roundOffLimitError(effectiveRoundOff.value));
    const preview = computed(() =>
        roundOffError.value ? { ok: false, reason: 'round_off_limit', message: roundOffError.value } : calculated.value,
    );

    const totals = computed(() => (preview.value.ok ? preview.value.totals : null));

    // The bill total with Round Off taken back out - what the "Suggested"
    // chip rounds. null while the bill can't be totalled or the box is unreadable.
    const totalBeforeRoundOff = computed(() =>
        totals.value ? totalBeforeRoundOffOf(totals.value.total, effectiveRoundOff.value) : null,
    );

    /** A cart line whose rate was never filled in (items with no sale price start blank). */
    function isRateMissing(line) {
        return line.rate === '' || line.rate === null || line.rate === undefined;
    }

    const previewError = computed(() => {
        if (roundOffError.value) return roundOffError.value;
        if (preview.value.ok || form.lines.length === 0) return null;

        const unpriced = form.lines.filter(isRateMissing);
        if (unpriced.length > 0) {
            const names = unpriced.map((line) => itemsById.value[line.item_id]?.name ?? t('an item'));

            return t('Enter a rate for {items} to see the total.', { items: names.join(', ') });
        }

        return preview.value.message;
    });

    /** A cart line's own total, or null while that line is still incomplete. */
    function lineTotal(index) {
        return totals.value ? totals.value.lines[index].line_total : null;
    }

    /** The amount still to settle after any TDS, or null while the bill does not add up. */
    const settlementDue = computed(() => totals.value?.settlement_due ?? null);

    // --- Split-cash/bank payment panel ---------------------------------------
    // Mirrors legacy's always-visible Cash Paid + Bank Paid fields (no
    // mode-select dropdown to open first): the cashier just types what was
    // received in each, and the actual `payment_mode` the backend needs
    // (cash|bank|partial|credit) is derived from those two numbers rather than
    // picked explicitly. `bank` and `partial` still require a bank account (a
    // real backend rule - see Sale::post()), and `partial` still requires
    // cash+bank to add up exactly to the settlement due (also a backend rule -
    // there is no partial-payment-plus-credit-remainder mode server-side), so
    // this keeps the same submit-blocking guardrails the previous payment-mode
    // dropdown had, just surfaced as an inline due/change banner instead.
    /** A cashier-typed amount as a canonical 2dp string, or null when it is not valid. */
    function enteredAmount(value) {
        const parsed = parseMoney(value === '' || value === null || value === undefined ? '0' : value);

        return parsed.ok ? parsed.value : null;
    }

    const cashReceived = computed(() => enteredAmount(form.cash_amount) ?? '0.00');
    const bankReceived = computed(() => enteredAmount(form.bank_amount) ?? '0.00');
    const totalReceived = computed(() => addMoney(cashReceived.value, bankReceived.value));

    const dueAmount = computed(() => {
        if (!settlementDue.value) return '0.00';
        const remaining = subtractMoney(settlementDue.value, totalReceived.value);

        return compareMoney(remaining, '0.00') > 0 ? remaining : '0.00';
    });

    const changeAmount = computed(() => {
        if (!settlementDue.value) return '0.00';
        const over = subtractMoney(totalReceived.value, settlementDue.value);

        return compareMoney(over, '0.00') > 0 ? over : '0.00';
    });

    const hasDue = computed(() => compareMoney(dueAmount.value, '0.00') > 0);
    const hasChange = computed(() => compareMoney(changeAmount.value, '0.00') > 0);

    /**
     * Which payment mode the two amounts add up to.
     *
     * Cash above the amount due is a normal counter sale: the customer hands over
     * a 1000 note for a 226 bill and gets change. That used to resolve to
     * 'partial', which then refused to balance and left Complete disabled with no
     * way to take the money (audit P1 "POS cannot give change"). The sale is
     * posted as cash for exactly the amount due; the change is a drawer matter,
     * not a ledger one. A bank leg still has to land on the exact amount, since
     * there is no change to give on a transfer.
     */
    const resolvedPaymentMode = computed(() => {
        if (!settlementDue.value) return 'credit';

        const cashIsZero = moneyEquals(cashReceived.value, '0.00');
        const bankIsZero = moneyEquals(bankReceived.value, '0.00');

        if (cashIsZero && bankIsZero) return 'credit';
        if (bankIsZero && compareMoney(cashReceived.value, settlementDue.value) >= 0) return 'cash';
        if (cashIsZero && moneyEquals(bankReceived.value, settlementDue.value)) return 'bank';

        return 'partial';
    });

    const showBankAccountField = computed(() => resolvedPaymentMode.value === 'bank' || resolvedPaymentMode.value === 'partial');

    // Exact, no tolerance (audit P0-4).
    const paymentBalanced = computed(() => {
        if (resolvedPaymentMode.value !== 'partial') return true;
        if (!settlementDue.value) return false;

        return moneyEquals(totalReceived.value, settlementDue.value);
    });

    // Quick pay ("Full Cash" / "Full Bank"): fill the exact settlement due, and
    // keep that one field tracking the due while it is still untouched (e.g. the
    // cashier then applies the suggested round-off). Any manual edit, split
    // payment, cart switch or reset makes the field differ from what quick pay
    // wrote, which drops the tracking, so typed amounts are never overwritten.
    let quickPay = null;

    // Tracking is set only after both writes so the sync watchers below do not
    // see a half-written pair and drop it.
    function quickPayFullCash() {
        if (!settlementDue.value) return;
        const amount = settlementDue.value;
        quickPay = null;
        form.cash_amount = amount;
        form.bank_amount = '0';
        quickPay = { field: 'cash_amount', other: 'bank_amount', amount };
    }

    function quickPayFullBank() {
        if (!settlementDue.value) return;
        const amount = settlementDue.value;
        quickPay = null;
        form.bank_amount = amount;
        form.cash_amount = '0';
        quickPay = { field: 'bank_amount', other: 'cash_amount', amount };
    }

    // Loading another cart (switch, add, remove, merge, restore) or a checkout
    // reset assigns form.lines a new array: whatever is in the payment fields
    // now belongs to that cart, not to a quick pay on the previous one.
    // Sync, so it runs before the settlementDue watcher below.
    watch(
        () => form.lines,
        () => {
            quickPay = null;
        },
        { flush: 'sync' },
    );

    // A manual edit that leaves the tracked state (even if retyped back to the
    // same value later) ends tracking. The re-sync below writes the new due into
    // quickPay.amount first, so its own write still matches and is kept.
    watch(
        [() => form.cash_amount, () => form.bank_amount],
        () => {
            if (!quickPay) return;

            const entered = enteredAmount(form[quickPay.field]);
            const otherEntered = enteredAmount(form[quickPay.other]);

            if (entered === null || otherEntered === null || !moneyEquals(entered, quickPay.amount) || !moneyEquals(otherEntered, '0.00')) {
                quickPay = null;
            }
        },
        { flush: 'sync' },
    );

    function quickPayReset() {
        quickPay = null;
        form.cash_amount = '';
        form.bank_amount = '';
    }

    watch(settlementDue, (due) => {
        if (!quickPay) return;

        const entered = enteredAmount(form[quickPay.field]);
        const otherEntered = enteredAmount(form[quickPay.other]);
        const untouched = entered !== null && otherEntered !== null && moneyEquals(entered, quickPay.amount) && moneyEquals(otherEntered, '0.00');

        if (!untouched || !due) {
            quickPay = null;

            return;
        }

        quickPay.amount = due;
        form[quickPay.field] = due;
    });

    return {
        quickPayFullCash,
        quickPayFullBank,
        quickPayReset,
        isPanInvoice,
        effectiveVatRate,
        roundOffEnabled,
        roundOffPrecision,
        preview,
        totals,
        totalBeforeRoundOff,
        isRateMissing,
        previewError,
        lineTotal,
        settlementDue,
        enteredAmount,
        cashReceived,
        bankReceived,
        totalReceived,
        dueAmount,
        changeAmount,
        hasDue,
        hasChange,
        resolvedPaymentMode,
        showBankAccountField,
        paymentBalanced,
    };
}
