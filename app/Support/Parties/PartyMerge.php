<?php

namespace App\Support\Parties;

use App\Enums\FiscalYearStatus;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\CapitalPurchase;
use App\Models\CapitalSale;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\PartyMergeRecord;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Receipt;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Support\Branches\BranchContext;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use ReflectionClassConstant;
use RuntimeException;
use Throwable;

/**
 * Merge an existing customer and an existing supplier into ONE combined party:
 * a single ledger account referenced by both a customers row and a suppliers
 * row (accounts.is_combined_party = true). See CombinedParty for the readers'
 * side of the same idea.
 *
 * BOTH party rows survive the merge, so every document that holds a
 * customer_id / supplier_id (sales, purchases, returns, quotations, receipts,
 * payments, capital documents, allocations) is left exactly as it is. The one
 * thing moved is the ledger: every journal_voucher_lines.account_id of the
 * ABSORBED account is relabelled to the SURVIVOR account (every fiscal year,
 * every branch, cancelled and reversed vouchers and OpeningBalance lines
 * included). The absorbed account row is then deleted, but only when
 * Account::deletionBlocker() agrees it is unreferenced. No line is deleted or
 * merged, so there is no opening-row consolidation: readers sum lines, and the
 * survivor simply owns both parties' lines.
 *
 * JE-01 exception: journal lines are immutable (audit JE-01, enforced by the
 * JournalVoucherLine model guards and the FK). This class holds the single
 * sanctioned exception, a bulk account_id relabel through DB::table() inside
 * BranchContext::unrestricted(). It never goes through Eloquent, and it never
 * changes a debit, credit, date, narration, branch or voucher id.
 *
 * Verification invariant (checked before commit, any failure rolls the whole
 * transaction back): after the relabel no line references the absorbed
 * account, and for every (fiscal year, branch) the survivor's debit total,
 * credit total and line count afterwards equal survivor-before plus
 * absorbed-before. All sums are integer-scaled SQL sums (amount x 100), never
 * floats.
 *
 * The net (debit - credit) deliberately counts every line, cancelled-status
 * vouchers and their Reversal vouchers alike, because that is what every
 * ledger reader does: a cancelled voucher is neutralised by its Reversal
 * voucher's offsetting lines, not by being skipped.
 *
 * Archived fiscal years keep their cold-storage copy with the old account name
 * (the archive denormalises account code/name and is never rewritten); the
 * live lines of those years are relabelled like any other.
 *
 * @phpstan-type PartyBlock array{id: int, name: string, mobile_no: string|null, address: string|null, tpin: string|null, account_id: int, account_code: string, subgroup: string|null, net: string, net_abs: string, side: string, line_count: int, document_counts: array<string, int>}
 */
final class PartyMerge
{
    /**
     * Attempts for the merge transaction. Every attempt starts from a full
     * rollback and re-reads, re-locks and re-checks everything (blockers
     * included), so repeating it after a deadlock or lock-wait timeout is safe.
     * Only effective when merge() is the outermost transaction.
     */
    private const TRANSACTION_ATTEMPTS = 3;

    /** Shown (under the `merge` key) when a posting keeps racing the merge. */
    public const BUSY_MESSAGE = 'Another user is posting to one of these accounts. Nothing was changed - try again in a moment.';

    /** The existing owner-only key that closes, reopens and archives fiscal years. */
    private const CLOSED_YEAR_PERMISSION = 'fiscal_year.close_archive';

    /**
     * Document tables per role: key shown to the UI => [model class, party column].
     *
     * @var array<string, array<string, array{0: class-string, 1: string}>>
     */
    private const DOCUMENTS = [
        'customer' => [
            'sales' => [Sale::class, 'customer_id'],
            'sale_returns' => [SalesReturn::class, 'customer_id'],
            'quotations' => [Quotation::class, 'customer_id'],
            'receipts' => [Receipt::class, 'customer_id'],
            'capital_sales' => [CapitalSale::class, 'customer_id'],
        ],
        'supplier' => [
            'purchases' => [Purchase::class, 'supplier_id'],
            'purchase_returns' => [PurchaseReturn::class, 'supplier_id'],
            'payments' => [Payment::class, 'supplier_id'],
            'capital_purchases' => [CapitalPurchase::class, 'supplier_id'],
        ],
    ];

    /**
     * Read-only picture of what merging these two parties would do.
     *
     * `blockers_by_keep` lists what stops the merge for each "keep" choice
     * (blockers($customer, $supplier, 'customer'|'supplier')); problems that
     * only affect one choice (a mobile clash with a third party, an absorbed
     * account still in use) appear in that choice's list only. `blockers` holds
     * the messages present in BOTH lists, i.e. hard blockers that apply whichever
     * choice is made (same order as the customer list); the merge is possible
     * with a given choice when that choice's list is empty. A branch-restricted
     * user gets the one branch-restriction message in all three.
     *
     * @return array{blockers: list<string>, blockers_by_keep: array{customer: list<string>, supplier: list<string>}, warnings: list<string>, customer: PartyBlock|null, supplier: PartyBlock|null, combined: array{net: string, net_abs: string, side: string}|null}
     */
    public static function preview(int $customerId, int $supplierId): array
    {
        $customer = Customer::query()->find($customerId);
        $supplier = Supplier::query()->find($supplierId);

        // netOf()/describe()/warnings() read every branch; a branch-restricted user gets only the blocker.
        if (! BranchContext::isUnrestricted()) {
            $restricted = ['Only a user with access to all branches can merge a customer and a supplier.'];

            return [
                'blockers' => $restricted,
                'blockers_by_keep' => ['customer' => $restricted, 'supplier' => $restricted],
                'warnings' => [],
                'customer' => null,
                'supplier' => null,
                'combined' => null,
            ];
        }

        $byKeep = [
            'customer' => self::blockers($customer, $supplier, 'customer'),
            'supplier' => self::blockers($customer, $supplier, 'supplier'),
        ];

        $result = [
            'blockers' => array_values(array_intersect($byKeep['customer'], $byKeep['supplier'])),
            'blockers_by_keep' => $byKeep,
            'warnings' => [],
            'customer' => null,
            'supplier' => null,
            'combined' => null,
        ];

        if ($customer === null || $supplier === null) {
            return $result;
        }

        $customerNet = self::netOf((int) $customer->account_id);
        $supplierNet = self::netOf((int) $supplier->account_id);

        $result['customer'] = self::describe('customer', $customer, $customerNet);
        $result['supplier'] = self::describe('supplier', $supplier, $supplierNet);
        $result['warnings'] = self::warnings([(int) $customer->account_id, (int) $supplier->account_id]);

        // One shared account is one ledger: its balance is not the sum of the two descriptions.
        $combined = (int) $customer->account_id === (int) $supplier->account_id
            ? $customerNet
            : $customerNet->plus($supplierNet);

        $result['combined'] = [
            'net' => $combined->toString(),
            'net_abs' => $combined->abs()->toString(),
            'side' => CombinedParty::sideOf($combined),
        ];

        return $result;
    }

    /**
     * Merge the customer and the supplier into one combined party.
     *
     * @param  string  $keep  'customer' keeps the customer's account (Sundry Debtors) and absorbs the supplier's;
     *                        'supplier' keeps the supplier's account (Sundry Creditors) and absorbs the customer's.
     *                        The kept party also supplies the shared name and contact details.
     * @return array{survivor_account_id: int, absorbed_account_id: int, kept: string, name: string, lines_moved: int, net: string, side: string}
     *
     * @throws ValidationException
     */
    public static function merge(int $customerId, int $supplierId, string $keep): array
    {
        if (! in_array($keep, ['customer', 'supplier'], true)) {
            throw ValidationException::withMessages(['keep' => 'Choose which record to keep.']);
        }

        $blockers = self::blockers(Customer::query()->find($customerId), Supplier::query()->find($supplierId), $keep);

        if ($blockers !== []) {
            throw ValidationException::withMessages(['merge' => implode(' ', $blockers)]);
        }

        try {
            return DB::transaction(fn (): array => self::mergeLocked($customerId, $supplierId, $keep), self::TRANSACTION_ATTEMPTS);
        } catch (Throwable $e) {
            // Only lock contention (deadlock, lock-wait timeout) and a foreign-key failure (a ledger
            // line landing on the account being removed) mean "a posting raced the merge"; the whole
            // transaction has been rolled back. Everything else (validation, verification failures,
            // real bugs) is rethrown untouched.
            if ($e instanceof ValidationException || ! self::isPostingRace($e)) {
                throw $e;
            }

            Log::warning('Party merge rolled back by a concurrent posting: '.$e->getMessage(), [
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
            ]);

            throw ValidationException::withMessages(['merge' => self::BUSY_MESSAGE]);
        }
    }

    /**
     * Whether $e (or anything it wraps) is a deadlock, a lock-wait timeout or a
     * foreign-key violation raised by the database.
     */
    private static function isPostingRace(Throwable $e): bool
    {
        $detector = new ConcurrencyErrorDetector;

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DeadlockException || $detector->causedByConcurrencyError($current)) {
                return true;
            }

            // MySQL 1451/1452 ("a foreign key constraint fails"), SQLite "FOREIGN KEY constraint failed".
            // Only the raw driver exception is inspected: a QueryException's message embeds the SQL and its
            // bound values (party names, addresses), which could contain the words by coincidence.
            if ($current instanceof PDOException && ! $current instanceof QueryException) {
                $code = (int) ($current->errorInfo[1] ?? 0);

                if (in_array($code, [1451, 1452], true) || stripos($current->getMessage(), 'FOREIGN KEY constraint failed') !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{survivor_account_id: int, absorbed_account_id: int, kept: string, name: string, lines_moved: int, net: string, side: string}
     */
    private static function mergeLocked(int $customerId, int $supplierId, string $keep): array
    {
        // C5: lock the party rows, then both account rows, each set in ascending id order.
        $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->first();
        $supplier = Supplier::query()->whereKey($supplierId)->lockForUpdate()->first();

        $accountIds = [];

        if ($customer !== null) {
            $accountIds[] = (int) $customer->account_id;
        }

        if ($supplier !== null) {
            $accountIds[] = (int) $supplier->account_id;
        }

        $accountIds = array_values(array_unique($accountIds));
        sort($accountIds);

        // Every posting (JournalVoucher::post) row-locks its fiscal year for the whole transaction,
        // after any supplier row it holds. Taking the same locks in the same order (party rows,
        // fiscal years ascending, accounts ascending) makes the merge wait for in-flight postings
        // and hold new ones back until it commits, instead of racing them for the account rows.
        // Everything read below (blockers, line totals) is therefore read under that lock.
        FiscalYear::query()->orderBy('id')->lockForUpdate()->pluck('id');

        foreach ($accountIds as $accountId) {
            Account::query()->whereKey($accountId)->lockForUpdate()->first();
        }

        $blockers = self::blockers($customer, $supplier, $keep);

        if ($blockers !== []) {
            throw ValidationException::withMessages(['merge' => implode(' ', $blockers)]);
        }

        $survivorId = (int) ($keep === 'customer' ? $customer->account_id : $supplier->account_id);
        $absorbedId = (int) ($keep === 'customer' ? $supplier->account_id : $customer->account_id);

        $absorbedAccount = Account::query()->findOrFail($absorbedId);
        $absorbedSubgroup = self::subgroupName($absorbedAccount);

        $details = self::mergedDetails($customer, $supplier, $keep);

        // Contact details of both rows as they were, so nothing the merge overwrites is lost from the audit trail.
        $partySnapshot = [
            'customer' => $customer->only(['id', 'name', 'mobile_no', 'address', 'email', 'tpin', 'account_id']),
            'supplier' => $supplier->only(['id', 'name', 'mobile_no', 'address', 'email', 'tpin', 'account_id']),
            'absorbed_account' => $absorbedAccount->only(['id', 'code', 'name']),
        ];

        $before = self::groupedTotals([$survivorId, $absorbedId]);
        $absorbedLines = array_sum(array_column($before[$absorbedId] ?? [], 'count'));

        // JE-01 exception (see the class docblock): relabel only, via the query
        // builder, never Eloquent. Amounts, dates and voucher ids stay as posted.
        $moved = BranchContext::unrestricted(function () use ($survivorId, $absorbedId, $customerId, $supplierId): int {
            $moved = DB::table('journal_voucher_lines')
                ->where('account_id', $absorbedId)
                ->update(['account_id' => $survivorId]);

            $now = now();

            DB::table('customers')->where('id', $customerId)->update(['account_id' => $survivorId, 'updated_at' => $now]);
            DB::table('suppliers')->where('id', $supplierId)->update(['account_id' => $survivorId, 'updated_at' => $now]);
            DB::table('accounts')->where('id', $survivorId)->update(['is_combined_party' => true, 'updated_at' => $now]);

            return $moved;
        });

        if ($moved !== $absorbedLines) {
            throw new RuntimeException("Party merge moved {$moved} ledger lines but expected {$absorbedLines}.");
        }

        // The absorbed account must now be unreferenced; any other reference
        // (a document, an agent, an item...) rolls the whole merge back.
        $fresh = Account::query()->findOrFail($absorbedId);

        if (($blocker = $fresh->deletionBlocker()) !== null) {
            throw new RuntimeException('The absorbed account cannot be removed: '.$blocker);
        }

        DB::table('accounts')->where('id', $absorbedId)->delete();

        CombinedParty::syncDetails(
            Customer::query()->findOrFail($customerId),
            Supplier::query()->findOrFail($supplierId),
            $details,
        );

        $after = self::groupedTotals([$survivorId, $absorbedId]);

        self::verify($survivorId, $absorbedId, $before, $after);

        $survivorNet = self::netOf($survivorId);
        $netsByYear = self::netsByYear($survivorId, $absorbedId, $before, $after);

        PartyMergeRecord::query()->create([
            'customer_id' => $customerId,
            'supplier_id' => $supplierId,
            'kept' => $keep,
            'survivor_account_id' => $survivorId,
            'absorbed_account_id' => $absorbedId,
            'absorbed_code' => (string) $absorbedAccount->code,
            'absorbed_name' => (string) $absorbedAccount->name,
            'absorbed_subgroup' => $absorbedSubgroup,
            'lines_moved' => $moved,
            'nets_by_year' => $netsByYear,
            'party_snapshot' => $partySnapshot,
            'user_id' => auth('web')->id(),
        ]);

        $survivorAccount = Account::query()->findOrFail($survivorId);

        ActivityLog::query()->create([
            'user_id' => auth('web')->id(),
            'action' => 'merged',
            'subject_type' => $survivorAccount->getMorphClass(),
            'subject_id' => $survivorAccount->getKey(),
            // activity_logs.description is VARCHAR(255); the whole sentence is capped, not just the names.
            'description' => Str::limit(sprintf(
                'Customer #%d and supplier #%d merged into one party "%s" (kept the %s ledger #%d; absorbed account #%d "%s", %d ledger lines moved)',
                $customerId,
                $supplierId,
                Str::limit((string) $details['name'], 40, '...'),
                $keep,
                $survivorId,
                $absorbedId,
                Str::limit((string) $absorbedAccount->name, 40, '...'),
                $moved,
            ), 250, '...'),
            'changes' => null,
        ]);

        return [
            'survivor_account_id' => $survivorId,
            'absorbed_account_id' => $absorbedId,
            'kept' => $keep,
            'name' => $details['name'],
            'lines_moved' => $moved,
            'net' => $survivorNet->toString(),
            'side' => CombinedParty::sideOf($survivorNet),
        ];
    }

    /**
     * Why these two parties cannot be merged right now (empty = they can).
     * $keep null checks both choices and reports which one fails.
     *
     * @return list<string>
     */
    private static function blockers(?Customer $customer, ?Supplier $supplier, ?string $keep): array
    {
        $blockers = [];

        // The merge relabels ledger lines in every branch and shows all-branch totals,
        // so a branch-restricted user must not run (or preview) it.
        if (! BranchContext::isUnrestricted()) {
            $blockers[] = 'Only a user with access to all branches can merge a customer and a supplier.';
        }

        if ($customer === null) {
            $blockers[] = 'The selected customer no longer exists.';
        }

        if ($supplier === null) {
            $blockers[] = 'The selected supplier no longer exists.';
        }

        if ($customer === null || $supplier === null) {
            return $blockers;
        }

        $customerAccountId = (int) $customer->account_id;
        $supplierAccountId = (int) $supplier->account_id;

        if ($customer->is_walk_in) {
            $blockers[] = 'The Walk-in customer cannot be merged.';
        }

        if (CombinedParty::customerIsCombined($customer)) {
            $blockers[] = 'The customer "'.$customer->name.'" is already a combined (Customer and Supplier) party.';
        }

        if (CombinedParty::supplierIsCombined($supplier)) {
            $blockers[] = 'The supplier "'.$supplier->name.'" is already a combined (Customer and Supplier) party.';
        }

        if ($customerAccountId === $supplierAccountId) {
            $blockers[] = 'These two records are already linked to one ledger account.';
        }

        $customerSubgroup = self::subgroupName(Account::query()->find($customerAccountId));
        $supplierSubgroup = self::subgroupName(Account::query()->find($supplierAccountId));

        if ($customerSubgroup !== 'Sundry Debtors') {
            $blockers[] = 'The customer "'.$customer->name.'" is not on a Sundry Debtors ledger, so it cannot be merged.';
        }

        if ($supplierSubgroup !== 'Sundry Creditors') {
            $blockers[] = 'The supplier "'.$supplier->name.'" is not on a Sundry Creditors ledger, so it cannot be merged.';
        }

        if ($blockers !== []) {
            return array_values(array_unique($blockers));
        }

        // A record of the other role left on the same ledger without being
        // flagged would be orphaned when its account is absorbed.
        if (DB::table('suppliers')->where('account_id', $customerAccountId)->exists()
            || DB::table('customers')->where('account_id', $supplierAccountId)->exists()) {
            return ['One of these records already shares its ledger account with a record of the other role that is not flagged as combined. Resolve that first, then merge.'];
        }

        // Keep-agnostic, so it lands in `blockers` and in both `blockers_by_keep` lists.
        $closedYears = self::closedYearNames([$customerAccountId, $supplierAccountId]);

        if ($closedYears !== [] && ! self::mayEditClosedYears()) {
            $blockers[] = 'These parties have entries in closed fiscal year(s) ('.implode(', ', $closedYears).'). Merging relabels those closed-year ledger lines, which only the owner (the "Close, reopen, relock and archive fiscal years" permission) may do.';
        }

        foreach (['customer', 'supplier'] as $choice) {
            if ($keep !== null && $keep !== $choice) {
                continue;
            }

            $absorbedAccount = Account::query()->find($choice === 'customer' ? $supplierAccountId : $customerAccountId);
            $label = $choice === 'customer' ? 'the customer' : 'the supplier';

            if ($absorbedAccount !== null && ($reason = self::absorbedObstacle($absorbedAccount, (int) $customer->id, (int) $supplier->id)) !== null) {
                $blockers[] = "Keeping {$label}: the other ledger account \"{$absorbedAccount->name}\" cannot be removed. {$reason}";
            }

            foreach (self::mobileClashes(self::mergedDetails($customer, $supplier, $choice), $customer, $supplier) as $clash) {
                $blockers[] = "Keeping {$label}: {$clash}";
            }
        }

        return array_values(array_unique($blockers));
    }

    /**
     * Why the absorbed account could not be deleted once its lines and its own
     * party row have moved to the survivor, or null when nothing else holds it.
     * Account::deletionBlocker() answers the same question but only after the
     * move; before it, the account's own lines and party row always block, so
     * this mirrors its checks minus those two (and the real, authoritative
     * deletionBlocker() call still runs inside the transaction).
     */
    private static function absorbedObstacle(Account $absorbed, int $customerId, int $supplierId): ?string
    {
        if ($absorbed->isSystemAccount() || in_array($absorbed->getOriginal('code'), Account::SEEDED_CODES, true)) {
            return 'It is a default system account.';
        }

        if ($absorbed->subAccounts()->exists()) {
            return 'It has sub-accounts.';
        }

        /** @var array<string, string> $references */
        $references = (new ReflectionClassConstant(Account::class, 'REFERENCES'))->getValue();
        $schema = DB::getSchemaBuilder();

        foreach ($references as $table => $columns) {
            if (! $schema->hasTable($table)) {
                continue;
            }

            foreach (explode(',', $columns) as $column) {
                if (! $schema->hasColumn($table, $column)) {
                    continue;
                }

                $query = DB::table($table)->where($column, $absorbed->getKey());

                if ($table === 'customers') {
                    $query->where('id', '!=', $customerId);
                } elseif ($table === 'suppliers') {
                    $query->where('id', '!=', $supplierId);
                }

                if ($query->exists()) {
                    return 'It is still in use by '.str_replace('_', ' ', $table).'.';
                }
            }
        }

        return null;
    }

    /**
     * The shared details: the kept party's value, falling back to the other
     * party's when the kept one is blank. The name always comes from the kept
     * party.
     *
     * @return array{name: string, mobile_no: string|null, address: string|null, email: string|null, tpin: string|null}
     */
    private static function mergedDetails(Customer $customer, Supplier $supplier, string $keep): array
    {
        [$primary, $secondary] = $keep === 'customer' ? [$customer, $supplier] : [$supplier, $customer];

        $pick = fn (string $field): ?string => filled($primary->{$field})
            ? (string) $primary->{$field}
            : (filled($secondary->{$field}) ? (string) $secondary->{$field} : null);

        return [
            'name' => (string) ($pick('name') ?? $primary->name),
            'mobile_no' => $pick('mobile_no'),
            'address' => $pick('address'),
            'email' => $pick('email'),
            'tpin' => $pick('tpin'),
        ];
    }

    /**
     * mobile_no is unique per table, so the shared number must not belong to
     * some OTHER customer or supplier row.
     *
     * @param  array{mobile_no: string|null}  $details
     * @return list<string>
     */
    private static function mobileClashes(array $details, Customer $customer, Supplier $supplier): array
    {
        $mobile = $details['mobile_no'] ?? null;

        if (blank($mobile)) {
            return [];
        }

        $clashes = [];

        if (DB::table('customers')->where('mobile_no', $mobile)->where('id', '!=', $customer->id)->exists()) {
            $clashes[] = "the mobile number {$mobile} already belongs to another customer.";
        }

        if (DB::table('suppliers')->where('mobile_no', $mobile)->where('id', '!=', $supplier->id)->exists()) {
            $clashes[] = "the mobile number {$mobile} already belongs to another supplier.";
        }

        return $clashes;
    }

    /**
     * Fiscal years (id, name, status) in which any of the accounts has a journal line, every branch.
     *
     * @param  list<int>  $accountIds
     * @return Collection<int, object>
     */
    private static function yearsWithLines(array $accountIds): Collection
    {
        return DB::table('journal_voucher_lines as l')
            ->join('journal_vouchers as v', 'v.id', '=', 'l.journal_voucher_id')
            ->join('fiscal_years as f', 'f.id', '=', 'v.fiscal_year_id')
            ->whereIn('l.account_id', $accountIds)
            ->select('f.id', 'f.name', 'f.status')
            ->distinct()
            ->orderBy('f.id')
            ->get();
    }

    /**
     * Names of the closed fiscal years (a year reopened for correction is still closed)
     * in which any of the accounts has a journal line.
     *
     * @param  list<int>  $accountIds
     * @return list<string>
     */
    private static function closedYearNames(array $accountIds): array
    {
        return self::yearsWithLines($accountIds)
            ->filter(fn ($year): bool => $year->status === FiscalYearStatus::Closed->value)
            ->map(fn ($year): string => (string) $year->name)
            ->values()
            ->all();
    }

    /**
     * Relabelling the ledger lines of a closed year changes closed books, so it needs the same
     * owner-only key that closes, reopens and archives a fiscal year. No user (console) never passes.
     */
    private static function mayEditClosedYears(): bool
    {
        return (bool) auth('web')->user()?->can(self::CLOSED_YEAR_PERMISSION);
    }

    /**
     * @param  list<int>  $accountIds
     * @return list<string>
     */
    private static function warnings(array $accountIds): array
    {
        $years = self::yearsWithLines($accountIds);

        $closed = $years->filter(fn ($year): bool => $year->status === FiscalYearStatus::Closed->value)->pluck('name')->all();
        $archivedIds = DB::table('fiscal_year_archives')->whereIn('fiscal_year_id', $years->pluck('id')->all())->pluck('fiscal_year_id')->all();
        $archived = $years->filter(fn ($year): bool => in_array($year->id, $archivedIds, false))->pluck('name')->all();

        $warnings = [];

        // A user without the closed-year key already sees a blocker for this; a "this is fine" note next to it would contradict it.
        if ($closed !== [] && self::mayEditClosedYears()) {
            $warnings[] = 'These parties have entries in closed fiscal year(s) ('.implode(', ', $closed).'). Their ledger lines are relabelled to the kept account; amounts, dates and vouchers do not change and the closed years keep working.';
        }

        if ($archived !== []) {
            $warnings[] = 'Fiscal year(s) '.implode(', ', $archived).' are archived. The archive files keep the old account name; the live ledger is relabelled and balances are unaffected.';
        }

        return $warnings;
    }

    /**
     * @return PartyBlock
     */
    private static function describe(string $role, Customer|Supplier $party, Money $net): array
    {
        $accountId = (int) $party->account_id;
        $account = Account::query()->find($accountId);

        $counts = [];

        foreach (self::DOCUMENTS[$role] as $key => [$model, $column]) {
            $table = (new $model)->getTable();

            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $counts[$key] = DB::table($table)->where($column, $party->id)->count();
            }
        }

        $lineCount = (int) DB::table('journal_voucher_lines')->where('account_id', $accountId)->count();

        return [
            'id' => (int) $party->id,
            'name' => (string) $party->name,
            'mobile_no' => $party->mobile_no,
            'address' => $party->address,
            'tpin' => $party->tpin,
            'account_id' => $accountId,
            'account_code' => (string) ($account?->code ?? ''),
            'subgroup' => self::subgroupName($account),
            'net' => $net->toString(),
            'net_abs' => $net->abs()->toString(),
            'side' => CombinedParty::sideOf($net),
            'line_count' => $lineCount,
            'document_counts' => $counts,
        ];
    }

    private static function subgroupName(?Account $account): ?string
    {
        if ($account === null || $account->account_subgroup_id === null) {
            return null;
        }

        return DB::table('account_subgroups')->where('id', $account->account_subgroup_id)->value('name');
    }

    /**
     * Net (debit - credit) of one account, all branches, in ONE fiscal year: the open year (latest year when none
     * is open). Closing balances are carried into the next year as OpeningBalance vouchers, so summing every year
     * would count a carried-forward balance once per year - every report scopes to a single year for that reason,
     * and this figure (shown in the preview, the flash message and the merge result) must match them.
     */
    private static function netOf(int $accountId): Money
    {
        $yearId = FiscalYear::query()->where('status', FiscalYearStatus::Open)->value('id')
            ?? FiscalYear::query()->orderByDesc('id')->value('id');

        $net = 0;

        foreach (self::groupedTotals([$accountId])[$accountId] ?? [] as $key => $row) {
            if ($yearId !== null && (int) strtok((string) $key, '|') !== (int) $yearId) {
                continue;
            }

            $net += $row['debit'] - $row['credit'];
        }

        return self::fromScaled($net);
    }

    /**
     * Debit total, credit total and line count (debit/credit as amount x 100,
     * integers) per account, fiscal year and branch. DB::table inside
     * BranchContext::unrestricted(): every branch's lines, cancelled ones too.
     *
     * @param  list<int>  $accountIds
     * @return array<int, array<string, array{debit: int, credit: int, count: int}>> account id => "year|branch" => totals
     */
    private static function groupedTotals(array $accountIds): array
    {
        return BranchContext::unrestricted(function () use ($accountIds): array {
            $cast = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';

            $rows = DB::table('journal_voucher_lines as l')
                ->join('journal_vouchers as v', 'v.id', '=', 'l.journal_voucher_id')
                ->whereIn('l.account_id', $accountIds)
                ->selectRaw(
                    "l.account_id, v.fiscal_year_id, l.branch_id,
                     COALESCE(SUM(CAST(ROUND(l.debit * 100) AS {$cast})), 0) as debit_scaled,
                     COALESCE(SUM(CAST(ROUND(l.credit * 100) AS {$cast})), 0) as credit_scaled,
                     COUNT(*) as line_count"
                )
                ->groupBy('l.account_id', 'v.fiscal_year_id', 'l.branch_id')
                ->get();

            $totals = [];

            foreach ($rows as $row) {
                $totals[(int) $row->account_id][(int) $row->fiscal_year_id.'|'.(int) $row->branch_id] = [
                    'debit' => (int) $row->debit_scaled,
                    'credit' => (int) $row->credit_scaled,
                    'count' => (int) $row->line_count,
                ];
            }

            return $totals;
        });
    }

    /**
     * The merge invariant: nothing left on the absorbed account, and for every
     * fiscal year and branch survivor_after == survivor_before + absorbed_before.
     *
     * @param  array<int, array<string, array{debit: int, credit: int, count: int}>>  $before
     * @param  array<int, array<string, array{debit: int, credit: int, count: int}>>  $after
     */
    private static function verify(int $survivorId, int $absorbedId, array $before, array $after): void
    {
        if (($after[$absorbedId] ?? []) !== []) {
            throw new RuntimeException('Party merge verification failed: ledger lines still reference the absorbed account.');
        }

        $empty = ['debit' => 0, 'credit' => 0, 'count' => 0];
        $keys = array_unique([
            ...array_keys($before[$survivorId] ?? []),
            ...array_keys($before[$absorbedId] ?? []),
            ...array_keys($after[$survivorId] ?? []),
        ]);

        foreach ($keys as $key) {
            $survivor = $before[$survivorId][$key] ?? $empty;
            $absorbed = $before[$absorbedId][$key] ?? $empty;
            $now = $after[$survivorId][$key] ?? $empty;

            foreach (['debit', 'credit', 'count'] as $field) {
                if ($now[$field] !== $survivor[$field] + $absorbed[$field]) {
                    throw new RuntimeException("Party merge verification failed for fiscal year/branch {$key}: {$field} totals do not add up.");
                }
            }
        }
    }

    /**
     * Per fiscal year: the survivor's net before and after, plus the absorbed
     * account's net before, as 2-decimal strings.
     *
     * @param  array<int, array<string, array{debit: int, credit: int, count: int}>>  $before
     * @param  array<int, array<string, array{debit: int, credit: int, count: int}>>  $after
     * @return array<string, array{before: string, absorbed_before: string, after: string}>
     */
    private static function netsByYear(int $survivorId, int $absorbedId, array $before, array $after): array
    {
        $sums = [];

        $add = function (int $accountId, array $source, string $field) use (&$sums): void {
            foreach ($source[$accountId] ?? [] as $key => $row) {
                $year = (string) explode('|', $key)[0];
                $sums[$year][$field] = ($sums[$year][$field] ?? 0) + $row['debit'] - $row['credit'];
            }
        };

        $add($survivorId, $before, 'before');
        $add($absorbedId, $before, 'absorbed_before');
        $add($survivorId, $after, 'after');

        ksort($sums);

        $result = [];

        foreach ($sums as $year => $row) {
            $result[$year] = [
                'before' => self::fromScaled($row['before'] ?? 0)->toString(),
                'absorbed_before' => self::fromScaled($row['absorbed_before'] ?? 0)->toString(),
                'after' => self::fromScaled($row['after'] ?? 0)->toString(),
            ];
        }

        return $result;
    }

    private static function fromScaled(int $scaled): Money
    {
        return Money::of(BigDecimal::of($scaled)->dividedBy(100, 2, RoundingMode::Unnecessary));
    }
}
