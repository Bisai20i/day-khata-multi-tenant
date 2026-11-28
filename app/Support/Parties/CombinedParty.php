<?php

namespace App\Support\Parties;

use App\Enums\VoucherType;
use App\Models\Customer;
use App\Models\Supplier;
use App\Support\Money\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * A "combined party" is one party that is both a Customer and a Supplier.
 *
 * Representation: ONE `accounts` row flagged `is_combined_party`, referenced by
 * BOTH a `customers` row and a `suppliers` row (`customers.account_id ==
 * suppliers.account_id`). Both party rows survive, so every document that holds
 * a customer_id / supplier_id is untouched; sales (Dr) and purchases (Cr) land
 * on the same ledger, so its net (debit - credit) is the party's net position.
 *
 * Reports place a combined account on the receivable side when its net is > 0,
 * on the payable side when < 0, and on neither when exactly 0 - see sideOf().
 */
final class CombinedParty
{
    /** Receivable side: the party owes us (net debit). */
    public const RECEIVABLE = 'receivable';

    /** Payable side: we owe the party (net credit). */
    public const PAYABLE = 'payable';

    /** Net is exactly zero. */
    public const SETTLED = 'settled';

    /**
     * The shared detail columns syncDetails() may write on a party row.
     * `citizenship` (customer only) and `area_id` (per party) are deliberately
     * NOT here.
     *
     * @var list<string>
     */
    private const DETAIL_KEYS = ['name', 'mobile_no', 'address', 'email', 'tpin'];

    /**
     * Whether the account is flagged as a combined party.
     */
    public static function isCombined(int $accountId): bool
    {
        return (bool) DB::table('accounts')->where('id', $accountId)->value('is_combined_party');
    }

    /**
     * @return list<int> ids of every account flagged is_combined_party
     */
    public static function combinedAccountIds(): array
    {
        return DB::table('accounts')
            ->where('is_combined_party', true)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * 'receivable' | 'payable' | 'settled' for a net (debit - credit) Money.
     * Exact comparison, no tolerance.
     */
    public static function sideOf(Money $net): string
    {
        if ($net->isPositive()) {
            return self::RECEIVABLE;
        }

        if ($net->isNegative()) {
            return self::PAYABLE;
        }

        return self::SETTLED;
    }

    public static function customerIsCombined(Customer $customer): bool
    {
        return $customer->account_id !== null && self::isCombined((int) $customer->account_id);
    }

    public static function supplierIsCombined(Supplier $supplier): bool
    {
        return $supplier->account_id !== null && self::isCombined((int) $supplier->account_id);
    }

    /**
     * Copy the shared details onto the customer row, the supplier row and their
     * shared account row, so the three can never drift apart.
     *
     * Written through DB::table so no model events fire (HasLedgerAccount's
     * `updated` hook, activity-log observers) - this is the one sanctioned bulk
     * writer for a combined party. Columns written: name, mobile_no, address,
     * email, tpin on each party row; name, phone (= mobile_no), address on the
     * account row. `citizenship` (customers only) and `area_id` are never
     * touched.
     *
     * $details keys (all optional; an absent key is not written):
     *   name, mobile_no, address, email, tpin   the shared values
     *   overwrite_blank (bool, default false)   when false, a blank (null / '' /
     *                                           whitespace) value never
     *                                           overwrites a non-blank stored
     *                                           value on that row, and a blank
     *                                           value is simply skipped for a
     *                                           blank stored one. When true,
     *                                           blank values are written
     *                                           verbatim (as NULL) - for a
     *                                           caller that has already
     *                                           resolved the final values (e.g.
     *                                           merge "keep" logic with its
     *                                           fallback) or an explicit clear.
     * `name` is NOT NULL, so a blank name is never written.
     *
     * The two models must already share one account_id (refresh them after any
     * repointing); a mismatch is a caller bug and throws a LogicException.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws ValidationException (key 'mobile_no') when the mobile number
     *                             belongs to a different party in the customers
     *                             table or in the suppliers table
     * @throws LogicException when the two rows do not share one account
     */
    public static function syncDetails(Customer $customer, Supplier $supplier, array $details): void
    {
        if ($customer->account_id === null || (int) $customer->account_id !== (int) $supplier->account_id) {
            throw new LogicException('syncDetails() needs a customer and a supplier that share one account.');
        }

        $overwriteBlank = ! empty($details['overwrite_blank']);
        $values = [];

        foreach (self::DETAIL_KEYS as $key) {
            if (! array_key_exists($key, $details)) {
                continue;
            }

            $values[$key] = self::clean($details[$key]);
        }

        if ($values === []) {
            return;
        }

        $now = now();
        $accountId = (int) $customer->account_id;

        DB::transaction(function () use ($customer, $supplier, $values, $overwriteBlank, $accountId, $now): void {
            $mobile = $values['mobile_no'] ?? null;

            if ($mobile !== null) {
                // A mobile number is unique per party table. Checked in BOTH
                // tables before any write, excluding each party's own row.
                self::assertMobileFree('customers', (int) $customer->getKey(), $mobile, 'customer');
                self::assertMobileFree('suppliers', (int) $supplier->getKey(), $mobile, 'supplier');
            }

            foreach ([['customers', (int) $customer->getKey()], ['suppliers', (int) $supplier->getKey()]] as [$table, $id]) {
                $row = DB::table($table)->where('id', $id)->lockForUpdate()->first();

                if ($row === null) {
                    continue;
                }

                $update = self::resolve($values, $row, $overwriteBlank, self::DETAIL_KEYS);

                if ($update !== []) {
                    DB::table($table)->where('id', $id)->update($update + ['updated_at' => $now]);
                }
            }

            $account = DB::table('accounts')->where('id', $accountId)->lockForUpdate()->first();

            if ($account !== null) {
                // accounts keeps the mobile number in `phone`; no email / tpin.
                $accountValues = [];
                foreach (['name' => 'name', 'mobile_no' => 'phone', 'address' => 'address'] as $key => $column) {
                    if (array_key_exists($key, $values)) {
                        $accountValues[$column] = $values[$key];
                    }
                }

                $update = self::resolve($accountValues, $account, $overwriteBlank, ['name', 'phone', 'address']);

                if ($update !== []) {
                    DB::table('accounts')->where('id', $accountId)->update($update + ['updated_at' => $now]);
                }
            }
        });
    }

    /**
     * Reject a mobile number that already belongs to a DIFFERENT party in
     * `$table` (the id is that party table's own row to exclude).
     *
     * @throws ValidationException
     */
    public static function assertMobileFree(string $table, int $ownId, string $mobile, string $label): void
    {
        $taken = DB::table($table)
            ->where('mobile_no', $mobile)
            ->where('id', '!=', $ownId)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'mobile_no' => "The mobile number {$mobile} already belongs to another {$label}.",
            ]);
        }
    }

    /**
     * Tick "Both": give the party a sibling row of the other kind on the SAME
     * account and flag the account as combined.
     *
     * The sibling copies name, address, mobile_no, email, tpin and area_id;
     * `citizenship` / `is_vat_registered` stay at their defaults. It is created
     * through the model (model events fire); account_id is preset, so
     * HasLedgerAccount's `creating` hook does not make a second account.
     * Idempotent: an already-combined account with a sibling returns it.
     *
     * @throws ValidationException (key 'both') for the walk-in customer,
     *                             (key 'mobile_no') when the mobile number already
     *                             belongs to a party in the sibling table
     * @throws LogicException when the party has no account, or the account
     *                        already has a sibling row that is not flagged
     *                        combined / more than one sibling row
     */
    public static function linkSibling(Customer|Supplier $party): Customer|Supplier
    {
        if ($party->getKey() === null || ! $party->account_id) {
            throw new LogicException('linkSibling() needs a saved party with an account.');
        }

        if ($party instanceof Customer && $party->is_walk_in) {
            throw ValidationException::withMessages([
                'both' => 'The walk-in customer cannot also be a supplier.',
            ]);
        }

        $accountId = (int) $party->account_id;
        [$siblingTable, $siblingLabel] = self::siblingTableOf($party);

        return DB::transaction(function () use ($party, $accountId, $siblingTable, $siblingLabel): Customer|Supplier {
            $account = DB::table('accounts')->where('id', $accountId)->lockForUpdate()->first();

            if ($account === null) {
                throw new LogicException("linkSibling(): account {$accountId} does not exist.");
            }

            // Plain read on purpose: the account-row lock above already
            // serializes every link/unlink of this account, and a locking read
            // by the non-unique account_id would take gap locks that deadlock
            // two concurrent links inserting into the same gap.
            $siblingIds = DB::table($siblingTable)
                ->where('account_id', $accountId)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if (count($siblingIds) > 1) {
                throw new LogicException("Account {$accountId} is shared by more than one {$siblingLabel} row.");
            }

            if (count($siblingIds) === 1) {
                if (! $account->is_combined_party) {
                    throw new LogicException("Account {$accountId} already has a {$siblingLabel} row but is not flagged combined.");
                }

                $existing = $party instanceof Customer
                    ? Supplier::query()->find($siblingIds[0])
                    : Customer::query()->find($siblingIds[0]);

                if ($existing === null) {
                    throw new LogicException("linkSibling(): {$siblingLabel} {$siblingIds[0]} vanished.");
                }

                return $existing;
            }

            $mobile = self::clean($party->mobile_no);

            if ($mobile !== null) {
                self::assertMobileFree($siblingTable, 0, $mobile, $siblingLabel);
            }

            $attributes = [
                'account_id' => $accountId,
                'area_id' => $party->area_id,
                'name' => trim((string) $party->name),
                'address' => self::clean($party->address),
                'mobile_no' => $mobile,
                'email' => self::clean($party->email),
                'tpin' => self::clean($party->tpin),
            ];

            try {
                $sibling = $party instanceof Customer
                    ? Supplier::query()->create($attributes)
                    : Customer::query()->create($attributes);
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent save took the mobile number between the check
                // above and this insert (the unique mobile_no index caught it).
                if ($mobile === null || ! str_contains($exception->getMessage(), 'mobile_no')) {
                    throw $exception;
                }

                throw ValidationException::withMessages([
                    'mobile_no' => "The mobile number {$mobile} already belongs to another {$siblingLabel}.",
                ]);
            }

            if ((int) $sibling->account_id !== $accountId) {
                throw new LogicException('linkSibling(): the sibling was given a different account.');
            }

            DB::table('accounts')->where('id', $accountId)->update([
                'is_combined_party' => true,
                'updated_at' => now(),
            ]);

            return $sibling;
        });
    }

    /**
     * Why un-ticking "Both" on this party's page is not allowed, or null when it
     * is. Un-ticking deletes the SIBLING row (the other kind) and keeps $party.
     */
    public static function unlinkBlockedReason(Customer|Supplier $party): ?string
    {
        $accountId = $party->account_id ? (int) $party->account_id : null;

        return self::blockedReasonFor($party, $accountId);
    }

    /**
     * Un-tick "Both": delete the sibling row (the other kind, which must have no
     * documents) and clear the account's combined flag. Re-checks every rule
     * under row locks. Idempotent when the account is already not combined.
     *
     * @throws ValidationException (key $errorKey) when unlinking is blocked
     */
    public static function unlinkSibling(Customer|Supplier $party, string $errorKey = 'both'): void
    {
        $ownTable = $party instanceof Customer ? 'customers' : 'suppliers';
        [$siblingTable] = self::siblingTableOf($party);

        DB::transaction(function () use ($party, $ownTable, $siblingTable, $errorKey): void {
            // Lock order matches PartyMerge::mergeLocked() / syncDetails():
            // party rows (customers, then suppliers), then the account row.
            // Locking the own row first would invert that order whenever the
            // own row is a supplier, so the own row's account_id is only a
            // hint here; the real check is that the own row is among the rows
            // locked by that account below (a locking read sees the latest
            // committed account_id and keeps it from changing under us).
            $hintAccountId = DB::table($ownTable)->where('id', $party->getKey())->value('account_id');

            if ($hintAccountId === null) {
                return;
            }

            $accountId = (int) $hintAccountId;

            $lockedIds = [];
            foreach (['customers', 'suppliers'] as $table) {
                $lockedIds[$table] = DB::table($table)
                    ->where('account_id', $accountId)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
            }

            if (! in_array((int) $party->getKey(), $lockedIds[$ownTable], true)) {
                throw ValidationException::withMessages([$errorKey => 'This party changed while saving. Reload the page and try again.']);
            }

            $account = DB::table('accounts')->where('id', $accountId)->lockForUpdate()->first();

            if ($account === null || ! $account->is_combined_party) {
                return;
            }

            $reason = self::blockedReasonFor($party, $accountId, true);

            if ($reason !== null) {
                throw ValidationException::withMessages([$errorKey => $reason]);
            }

            DB::table($siblingTable)->where('account_id', $accountId)->delete();

            DB::table('accounts')->where('id', $accountId)->update([
                'is_combined_party' => false,
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * A soft warning before ticking "Both": a SEPARATE party of the other kind
     * (own account, not already combined with a $side party) has the same name
     * (case-insensitive, trimmed) or the same non-blank TPIN. Never throws.
     *
     * @param  'customer'|'supplier'  $side  the side currently being saved
     */
    public static function duplicateWarning(string $side, string $name, ?string $tpin, ?int $excludeAccountId = null): ?string
    {
        try {
            $sideTable = $side === 'supplier' ? 'suppliers' : 'customers';
            $otherTable = $side === 'supplier' ? 'customers' : 'suppliers';
            $otherLabel = $side === 'supplier' ? 'customer' : 'supplier';

            $name = trim($name);
            $tpin = self::clean($tpin);

            if ($name === '' && $tpin === null) {
                return null;
            }

            $query = DB::table($otherTable)
                ->whereNotNull("{$otherTable}.account_id")
                ->whereNotExists(function ($sub) use ($sideTable, $otherTable): void {
                    $sub->selectRaw('1')
                        ->from($sideTable)
                        ->whereColumn("{$sideTable}.account_id", "{$otherTable}.account_id");
                })
                ->where(function ($match) use ($otherTable, $name, $tpin): void {
                    if ($name !== '') {
                        $match->orWhereRaw("LOWER(TRIM({$otherTable}.name)) = ?", [mb_strtolower($name)]);
                    }

                    if ($tpin !== null) {
                        $match->orWhereRaw("TRIM({$otherTable}.tpin) = ?", [$tpin]);
                    }
                });

            if ($excludeAccountId !== null) {
                $query->where("{$otherTable}.account_id", '!=', $excludeAccountId);
            }

            $names = $query
                ->orderBy("{$otherTable}.id")
                ->limit(20)
                ->pluck("{$otherTable}.name")
                ->map(fn ($found): string => trim((string) $found))
                ->unique()
                ->take(3)
                ->values()
                ->all();

            if ($names === []) {
                return null;
            }

            $quoted = implode(', ', array_map(fn (string $found): string => "\"{$found}\"", $names));

            return "A separate {$otherLabel} {$quoted} with the same name or TPIN already exists. "
                ."It has its own ledger and history; ticking Both will create a second {$otherLabel} record. "
                .'If it is the SAME party, cancel and use "Merge" on the Customers / Suppliers page instead.';
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The rule chain behind unlinkBlockedReason(), for an account id read by
     * the caller (fresh under a lock in unlinkSibling()).
     *
     * $locking = true (unlinkSibling(), inside its transaction) makes every
     * existence check a locking read: under MySQL REPEATABLE READ a plain read
     * may answer from a snapshot taken before the row locks were granted and
     * miss a document committed meanwhile. unlinkBlockedReason() (display /
     * pre-check, no transaction) stays plain.
     */
    private static function blockedReasonFor(Customer|Supplier $party, ?int $accountId, bool $locking = false): ?string
    {
        $isCustomer = $party instanceof Customer;
        [$siblingTable, $siblingLabel] = self::siblingTableOf($party);

        $lock = static function (Builder $query) use ($locking): Builder {
            return $locking ? $query->lockForUpdate() : $query;
        };

        $account = $accountId === null ? null : $lock(DB::table('accounts')->where('id', $accountId))->first();

        if ($account === null || ! $account->is_combined_party) {
            return 'This party is not both a customer and a supplier.';
        }

        $walkIn = $isCustomer
            ? (bool) $party->is_walk_in
            : $lock(DB::table('customers')->where('account_id', $accountId)->where('is_walk_in', true))->exists();

        if ($walkIn) {
            return 'The walk-in customer cannot be unlinked.';
        }

        if (Schema::hasTable('party_merges')
            && $lock(DB::table('party_merges')->where('survivor_account_id', $accountId))->exists()) {
            return 'This party was created by merging a separate customer and supplier record and must stay linked as both a customer and a supplier.';
        }

        $subgroup = $account->account_subgroup_id === null
            ? null
            : DB::table('account_subgroups')->where('id', $account->account_subgroup_id)->value('name');
        $homeSubgroup = $isCustomer ? 'Sundry Debtors' : 'Sundry Creditors';
        $otherSubgroup = $isCustomer ? 'Sundry Creditors' : 'Sundry Debtors';

        if ($subgroup !== $homeSubgroup) {
            if ($subgroup !== $otherSubgroup) {
                return 'This party\'s ledger is not under the Sundry Debtors or Sundry Creditors subgroup, so Both cannot be removed from here. Move it back first.';
            }

            return $isCustomer
                ? 'This party\'s ledger is kept under the supplier group, so the supplier record must stay. Un-tick "Both" from the Supplier page instead.'
                : 'This party\'s ledger is kept under the customer group, so the customer record must stay. Un-tick "Both" from the Customer page instead.';
        }

        $siblingIds = $lock(DB::table($siblingTable)->where('account_id', $accountId))->pluck('id')->all();

        if ($siblingIds === []) {
            return null;
        }

        $found = self::documentKinds($isCustomer ? 'supplier' : 'customer', $siblingIds, $locking);

        if ($isCustomer) {
            // The sibling being removed is the supplier. A credit fixed-asset
            // purchase posts its payable to the supplier's (shared) account but
            // stores no supplier_id, so documentKinds() cannot see it.
            $fixedAssetPurchases = self::fixedAssetPurchaseCount($accountId, $locking);

            if ($fixedAssetPurchases > 0) {
                $found[] = "{$fixedAssetPurchases} fixed-asset purchase(s) on credit";
            }
        }

        if ($found !== []) {
            return "The {$siblingLabel} record of this party already has ".implode(', ', $found)
                .', so it cannot be removed. The party must stay both a customer and a supplier.';
        }

        return null;
    }

    /**
     * Document kinds (with counts) that reference any of the given party rows.
     * Tables/columns that do not exist are skipped.
     *
     * @param  'customer'|'supplier'  $kind  the kind of the rows in $partyIds
     * @param  list<int|string>  $partyIds
     * @param  bool  $locking  count with a locking read (see blockedReasonFor())
     * @return list<string> e.g. ['2 purchase(s)', '1 payment(s)']
     */
    private static function documentKinds(string $kind, array $partyIds, bool $locking = false): array
    {
        $map = $kind === 'customer'
            ? [
                ['sales', 'customer_id', 'sale(s)'],
                ['sales_returns', 'customer_id', 'sales return(s)'],
                ['quotations', 'customer_id', 'quotation(s)'],
                ['receipts', 'customer_id', 'receipt(s)'],
                ['capital_sales', 'customer_id', 'capital sale(s)'],
            ]
            : [
                ['purchases', 'supplier_id', 'purchase(s)'],
                ['purchase_returns', 'supplier_id', 'purchase return(s)'],
                ['payments', 'supplier_id', 'payment(s)'],
                ['capital_purchases', 'supplier_id', 'capital purchase(s)'],
            ];

        $hasColumn = [];
        $found = [];

        foreach ($map as [$table, $column, $label]) {
            $key = "{$table}.{$column}";
            $hasColumn[$key] ??= Schema::hasColumn($table, $column);

            if (! $hasColumn[$key]) {
                continue;
            }

            $query = DB::table($table)->whereIn($column, $partyIds);

            if ($locking) {
                $query->lockForUpdate();
            }

            $count = $query->count();

            if ($count > 0) {
                $found[] = "{$count} {$label}";
            }
        }

        return $found;
    }

    /**
     * Number of FixedAssetPurchase vouchers with a line on the account (a
     * credit fixed-asset purchase credits the supplier's account). 0 when the
     * journal tables/columns do not exist.
     *
     * @param  bool  $locking  count with a locking read (see blockedReasonFor())
     */
    private static function fixedAssetPurchaseCount(int $accountId, bool $locking = false): int
    {
        if (! Schema::hasColumn('journal_voucher_lines', 'account_id')
            || ! Schema::hasColumn('journal_voucher_lines', 'journal_voucher_id')
            || ! Schema::hasColumn('journal_vouchers', 'voucher_type')) {
            return 0;
        }

        $query = DB::table('journal_voucher_lines')
            ->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_voucher_lines.journal_voucher_id')
            ->where('journal_voucher_lines.account_id', $accountId)
            ->where('journal_vouchers.voucher_type', VoucherType::FixedAssetPurchase->value)
            ->distinct();

        if ($locking) {
            $query->lockForUpdate();
        }

        return (int) $query->count('journal_voucher_lines.journal_voucher_id');
    }

    /**
     * The opposite party table and its singular label.
     *
     * @return array{0: 'customers'|'suppliers', 1: 'customer'|'supplier'}
     */
    private static function siblingTableOf(Customer|Supplier $party): array
    {
        return $party instanceof Customer ? ['suppliers', 'supplier'] : ['customers', 'customer'];
    }

    /**
     * The columns that actually need writing on one row.
     *
     * @param  array<string, string|null>  $values
     * @param  list<string>  $columns
     * @return array<string, string|null>
     */
    private static function resolve(array $values, object $row, bool $overwriteBlank, array $columns): array
    {
        $update = [];

        foreach ($columns as $column) {
            if (! array_key_exists($column, $values)) {
                continue;
            }

            $new = $values[$column];
            $current = self::clean($row->{$column} ?? null);

            if ($new === null) {
                // `name` is NOT NULL; every other column may be cleared, but
                // only when the caller asked for blanks to be written.
                if ($column === 'name' || ! $overwriteBlank || $current === null) {
                    continue;
                }
            }

            if ($new !== ($row->{$column} ?? null)) {
                $update[$column] = $new;
            }
        }

        return $update;
    }

    /**
     * Trim a detail; blank becomes null (the unique mobile column must never
     * hold '' for two rows).
     */
    private static function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
