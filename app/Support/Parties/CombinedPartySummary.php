<?php

namespace App\Support\Parties;

use App\Enums\VoucherType;
use App\Models\Account;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The "sold X, bought Y, net Z" strip for a combined party's ledger.
 *
 * fromBook() is pure: it reads only a LedgerBook::build() result (plus the
 * reversal map build() looks up), so the window, branch and project filters
 * always match the ledger it sits above. Every period entry lands in exactly
 * one bucket by its voucher type:
 *
 *   total_receivable  debits on sale vouchers (Sale, SaleAbbreviated, SalePan, SaleAmendment, CapitalSale)
 *   sales_returns     credits on SaleReturn vouchers
 *   total_payable     credits on purchase vouchers (Purchase, PurchaseAmendment, CapitalPurchase, FixedAssetPurchase)
 *   purchase_returns  debits on PurchaseReturn vouchers
 *   settlements_dr/cr every other debit / credit (receipts, payments, journals,
 *                     unresolved reversals, ...), plus the "wrong-side" amount
 *                     of a sale/purchase/return voucher, so nothing is dropped
 *
 * A Reversal voucher whose original is a sale/purchase-family voucher nets
 * against the original's buckets instead of inflating settlements: each of
 * its lines mirrors a line of the original, so it is subtracted from the
 * bucket the mirrored line went to (a cancelled sale's credit reduces
 * total_receivable, its debit reduces settlements_cr, and so on). A bucket can
 * therefore go negative (a sale before the window cancelled inside it); it is
 * never clamped, so footing stays exact.
 *
 * Opening Balance vouchers never appear among the entries; they sit in the
 * book's opening, reported here as opening_net.
 *
 * Sub-accounts: when the book was built with sub-accounts included, their
 * lines (isSubAccount = true) are bucketed like the account's own, so the
 * summary covers the account and its sub-accounts, matching the opening and
 * closing of the same book.
 *
 * @phpstan-type Summary array{total_receivable: string, sales_returns: string, total_payable: string, purchase_returns: string, settlements_dr: string, settlements_cr: string, opening_net: string, net: string, side: string, footing_ok: bool}
 */
final class CombinedPartySummary
{
    /** @var list<string> */
    private const SALE_TYPES = [
        VoucherType::Sale->value,
        VoucherType::SaleAbbreviated->value,
        VoucherType::SalePan->value,
        // An edited bill's replacement voucher (Sale::amend()): still a sale.
        VoucherType::SaleAmendment->value,
        VoucherType::CapitalSale->value,
    ];

    /** @var list<string> */
    private const SALE_RETURN_TYPES = [
        VoucherType::SaleReturn->value,
    ];

    /** @var list<string> */
    private const PURCHASE_TYPES = [
        VoucherType::Purchase->value,
        // An edited bill's replacement voucher (Purchase::amend()): still a purchase.
        VoucherType::PurchaseAmendment->value,
        VoucherType::CapitalPurchase->value,
        VoucherType::FixedAssetPurchase->value,
    ];

    /** @var list<string> */
    private const PURCHASE_RETURN_TYPES = [
        VoucherType::PurchaseReturn->value,
    ];

    /** Keeps each whereIn well under SQLite's bound-parameter limit. */
    private const LOOKUP_CHUNK = 500;

    /**
     * The summary for $account's ledger book, or null when the account is
     * not a combined party.
     *
     * @param  array{entries: list<array<string, mixed>>, openingBalance: string, closingBalance: string, periodDebit?: string, periodCredit?: string}  $book
     * @return Summary|null
     */
    public static function build(Account $account, array $book): ?array
    {
        if (! self::isCombined($account)) {
            return null;
        }

        return self::fromBook($book, self::reversedTypes($book['entries'] ?? []));
    }

    /**
     * @param  array{entries: list<array<string, mixed>>, openingBalance: string, closingBalance: string, periodDebit?: string, periodCredit?: string}  $book
     * @param  array<int, string>  $reversedTypes  Reversal voucher id => the voucher type value of the voucher it reverses.
     * @return Summary
     */
    public static function fromBook(array $book, array $reversedTypes = []): array
    {
        $receivable = Money::zero();
        $salesReturns = Money::zero();
        $payable = Money::zero();
        $purchaseReturns = Money::zero();
        $settlementsDr = Money::zero();
        $settlementsCr = Money::zero();

        // Reversal amounts netted against an opposite-side bucket, and the raw
        // entry totals (used only when the book carries no period totals).
        $nettedDebits = Money::zero();
        $nettedCredits = Money::zero();
        $rawDebit = Money::zero();
        $rawCredit = Money::zero();

        foreach ($book['entries'] ?? [] as $entry) {
            $type = (string) ($entry['voucherType'] ?? '');
            $debit = Money::of((string) ($entry['debit'] ?? '0'));
            $credit = Money::of((string) ($entry['credit'] ?? '0'));

            $rawDebit = $rawDebit->plus($debit);
            $rawCredit = $rawCredit->plus($credit);

            $originalType = $type === VoucherType::Reversal->value
                ? self::originalTypeOf($entry, $reversedTypes)
                : null;

            if ($originalType !== null && in_array($originalType, self::SALE_TYPES, true)) {
                $receivable = $receivable->minus($credit);
                $settlementsCr = $settlementsCr->minus($debit);
                $nettedCredits = $nettedCredits->plus($credit);
                $nettedDebits = $nettedDebits->plus($debit);
            } elseif ($originalType !== null && in_array($originalType, self::SALE_RETURN_TYPES, true)) {
                $salesReturns = $salesReturns->minus($debit);
                $settlementsDr = $settlementsDr->minus($credit);
                $nettedCredits = $nettedCredits->plus($credit);
                $nettedDebits = $nettedDebits->plus($debit);
            } elseif ($originalType !== null && in_array($originalType, self::PURCHASE_TYPES, true)) {
                $payable = $payable->minus($debit);
                $settlementsDr = $settlementsDr->minus($credit);
                $nettedCredits = $nettedCredits->plus($credit);
                $nettedDebits = $nettedDebits->plus($debit);
            } elseif ($originalType !== null && in_array($originalType, self::PURCHASE_RETURN_TYPES, true)) {
                $purchaseReturns = $purchaseReturns->minus($credit);
                $settlementsCr = $settlementsCr->minus($debit);
                $nettedCredits = $nettedCredits->plus($credit);
                $nettedDebits = $nettedDebits->plus($debit);
            } elseif (in_array($type, self::SALE_TYPES, true)) {
                $receivable = $receivable->plus($debit);
                $settlementsCr = $settlementsCr->plus($credit);
            } elseif (in_array($type, self::SALE_RETURN_TYPES, true)) {
                $salesReturns = $salesReturns->plus($credit);
                $settlementsDr = $settlementsDr->plus($debit);
            } elseif (in_array($type, self::PURCHASE_TYPES, true)) {
                $payable = $payable->plus($credit);
                $settlementsDr = $settlementsDr->plus($debit);
            } elseif (in_array($type, self::PURCHASE_RETURN_TYPES, true)) {
                $purchaseReturns = $purchaseReturns->plus($debit);
                $settlementsCr = $settlementsCr->plus($credit);
            } else {
                $settlementsDr = $settlementsDr->plus($debit);
                $settlementsCr = $settlementsCr->plus($credit);
            }
        }

        $openingNet = Money::of((string) ($book['openingBalance'] ?? '0'));
        $net = Money::of((string) ($book['closingBalance'] ?? '0'));

        return [
            'total_receivable' => $receivable->toString(),
            'sales_returns' => $salesReturns->toString(),
            'total_payable' => $payable->toString(),
            'purchase_returns' => $purchaseReturns->toString(),
            'settlements_dr' => $settlementsDr->toString(),
            'settlements_cr' => $settlementsCr->toString(),
            'opening_net' => $openingNet->toString(),
            'net' => $net->toString(),
            'side' => CombinedParty::sideOf($net),
            'footing_ok' => self::foots(
                $book,
                $receivable->plus($purchaseReturns)->plus($settlementsDr),
                $salesReturns->plus($payable)->plus($settlementsCr),
                $nettedDebits->plus($nettedCredits),
                $rawDebit,
                $rawCredit,
                $openingNet,
                $net,
            ),
        ];
    }

    /**
     * Checks the buckets against the book's independent period totals.
     *
     * Every debit lands either in a debit-side bucket (+) or, on a netted
     * reversal, in a credit-side bucket (-); likewise every credit. So each
     * side's buckets plus everything netted must equal that side's period
     * total, and opening + periodDebit - periodCredit must equal the closing
     * net. Never throws: an unreadable total simply fails the check.
     *
     * @param  array<string, mixed>  $book
     */
    private static function foots(array $book, Money $debitBuckets, Money $creditBuckets, Money $netted, Money $rawDebit, Money $rawCredit, Money $openingNet, Money $net): bool
    {
        try {
            $periodDebit = array_key_exists('periodDebit', $book) ? Money::of((string) $book['periodDebit']) : $rawDebit;
            $periodCredit = array_key_exists('periodCredit', $book) ? Money::of((string) $book['periodCredit']) : $rawCredit;

            return $debitBuckets->plus($netted)->isEqualTo($periodDebit)
                && $creditBuckets->plus($netted)->isEqualTo($periodCredit)
                && $openingNet->plus($periodDebit)->minus($periodCredit)->isEqualTo($net);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The original voucher type of a Reversal entry, or null when the entry
     * carries no voucher id or its original could not be resolved.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<int, string>  $reversedTypes
     */
    private static function originalTypeOf(array $entry, array $reversedTypes): ?string
    {
        $voucherId = $entry['voucherId'] ?? null;

        if (! is_int($voucherId) && ! (is_string($voucherId) && ctype_digit($voucherId))) {
            return null;
        }

        return $reversedTypes[(int) $voucherId] ?? null;
    }

    /**
     * Reversal voucher id => voucher type of the voucher it reverses
     * (journal_vouchers.reversal_of_id), for the Reversal entries in the book,
     * in one batched lookup. Entries without a voucherId are skipped; a failed
     * lookup yields an empty map, leaving reversals in settlements.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array<int, string>
     */
    private static function reversedTypes(array $entries): array
    {
        $reversalIds = [];

        foreach ($entries as $entry) {
            if ((string) ($entry['voucherType'] ?? '') !== VoucherType::Reversal->value) {
                continue;
            }

            $voucherId = $entry['voucherId'] ?? null;

            if (is_int($voucherId) || (is_string($voucherId) && ctype_digit($voucherId))) {
                $reversalIds[(int) $voucherId] = (int) $voucherId;
            }
        }

        if ($reversalIds === []) {
            return [];
        }

        try {
            $map = [];

            foreach (array_chunk(array_values($reversalIds), self::LOOKUP_CHUNK) as $chunk) {
                $rows = DB::table('journal_vouchers as reversal')
                    ->join('journal_vouchers as original', 'original.id', '=', 'reversal.reversal_of_id')
                    ->whereIn('reversal.id', $chunk)
                    ->get(['reversal.id as reversal_id', 'original.voucher_type as original_type']);

                foreach ($rows as $row) {
                    $map[(int) $row->reversal_id] = (string) $row->original_type;
                }
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Reads the already-loaded is_combined_party attribute; only when it was
     * not selected does it fall back to a lookup, which yields false when the
     * column does not exist yet.
     */
    private static function isCombined(Account $account): bool
    {
        if (array_key_exists('is_combined_party', $account->getAttributes())) {
            return (bool) $account->is_combined_party;
        }

        try {
            return CombinedParty::isCombined((int) $account->id);
        } catch (Throwable) {
            return false;
        }
    }
}
