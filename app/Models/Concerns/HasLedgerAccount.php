<?php

namespace App\Models\Concerns;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\AccountSubgroup;
use App\Support\Parties\CombinedParty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Gives a master-data model (Customer, Supplier, Agent) its own ledger
 * Account, auto-created on first save and kept in sync on update. Mirrors the
 * legacy app's "creating a customer/supplier also writes a mainaccount
 * row" behavior (see CustomerController::store/update), normalized onto
 * a real foreign key instead of a matched-by-string denormalized copy.
 */
trait HasLedgerAccount
{
    protected static function bootHasLedgerAccount(): void
    {
        static::creating(function (Model $model): void {
            if (! $model->account_id) {
                $model->account_id = $model->makeLedgerAccount()->id;
            }
        });

        // Combined party only: refuse, BEFORE the row is saved, a mobile number
        // the sibling party table already gives to somebody else, so a clash
        // cannot leave the two rows half-synced.
        static::updating(function (Model $model): void {
            if (! $model->isDirty('mobile_no') || ! filled($model->mobile_no)) {
                return;
            }

            $sibling = $model->combinedSiblingRow();

            if ($sibling !== null) {
                CombinedParty::assertMobileFree($sibling['table'], $sibling['id'], (string) $model->mobile_no, $sibling['label']);
            }
        });

        // The account and the combined sibling are written together or not at all. Callers that
        // already hold a transaction (the customer/supplier controllers) simply nest into it; the
        // party row itself is covered by that outer transaction, never by this hook.
        static::updated(function (Model $model): void {
            DB::transaction(function () use ($model): void {
                if ($model->wasChanged(['name', 'mobile_no', 'address'])) {
                    $model->account?->update([
                        'name' => $model->name,
                        'phone' => $model->mobile_no,
                        'address' => $model->address,
                    ]);
                }

                $model->syncCombinedSibling();
            });
        });
    }

    /**
     * Whether this party's account is shared with the other party kind (the
     * account is flagged is_combined_party). Read fresh from the database, not
     * from a possibly stale loaded relation.
     */
    public function isCombinedParty(): bool
    {
        if (! $this->account_id) {
            return false;
        }

        return (bool) DB::table('accounts')->where('id', $this->account_id)->value('is_combined_party');
    }

    /**
     * Party-picker query: selects exactly $columns (unqualified party columns,
     * 'id' included) plus a boolean `is_combined` (cast, so a driver returning "0" cannot read truthy in JS) telling whether the
     * party's account is shared with the other party kind, so the picker can
     * tag it "Both". One correlated subquery on accounts, no extra round trip.
     *
     * @param  Builder<static>  $query
     * @param  list<string>  $columns
     */
    public function scopeWithCombinedFlag(Builder $query, array $columns): void
    {
        $table = $this->getTable();

        $query->select(array_map(fn (string $column): string => "{$table}.{$column}", $columns))
            ->withCasts(['is_combined' => 'boolean'])
            ->addSelect(['is_combined' => DB::table('accounts')
                ->select('is_combined_party')
                ->whereColumn('accounts.id', "{$table}.account_id")
                ->limit(1)]);
    }

    /**
     * The other-kind party row sharing this party's combined account: a
     * customer's supplier row or a supplier's customer row. Null for a
     * non-combined party and for models that are neither (agents).
     *
     * @return array{table: string, id: int, label: string}|null
     */
    protected function combinedSiblingRow(): ?array
    {
        [$table, $label] = match ($this->getTable()) {
            'customers' => ['suppliers', 'supplier'],
            'suppliers' => ['customers', 'customer'],
            default => [null, null],
        };

        if ($table === null || ! $this->isCombinedParty()) {
            return null;
        }

        $id = DB::table($table)->where('account_id', $this->account_id)->value('id');

        return $id === null ? null : ['table' => $table, 'id' => (int) $id, 'label' => $label];
    }

    /**
     * Mirror an edit of one half of a combined party onto the other half.
     * Written with DB::table (no model events), so it cannot recurse back into
     * this hook. Only the columns that changed are copied; the sibling's own
     * columns (citizenship, area_id, is_vat_registered, ...) are never touched.
     * The account row is already handled by the caller of this method.
     */
    protected function syncCombinedSibling(): void
    {
        $changed = array_values(array_intersect(
            ['name', 'mobile_no', 'address', 'email', 'tpin'],
            array_keys($this->getChanges()),
        ));

        if ($changed === []) {
            return;
        }

        $sibling = $this->combinedSiblingRow();

        if ($sibling === null) {
            return;
        }

        $values = [];

        foreach ($changed as $column) {
            $values[$column] = $this->getAttribute($column);
        }

        DB::table($sibling['table'])
            ->where('id', $sibling['id'])
            ->update($values + ['updated_at' => now()]);
    }

    /**
     * Name of the account subgroup new records of this model are filed
     * under (e.g. "Sundry Debtors" for customers, "Sundry Creditors" for
     * suppliers). Must already exist - seeded by ChartOfAccountsSeeder.
     */
    abstract protected function ledgerAccountSubgroupName(): string;

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    protected function makeLedgerAccount(): Account
    {
        $subgroupName = $this->ledgerAccountSubgroupName();
        $subgroup = AccountSubgroup::where('name', $subgroupName)->first();

        if (! $subgroup) {
            $groupName = method_exists($this, 'ledgerAccountGroupName')
                ? $this->ledgerAccountGroupName()
                : 'Current Liabilities';

            $group = AccountGroup::where('name', $groupName)->first() ?? AccountGroup::first();

            $subgroup = AccountSubgroup::create([
                'account_group_id' => $group?->id,
                'name' => $subgroupName,
            ]);
        }

        return $subgroup->accounts()->create([
            'name' => $this->name,
            'phone' => $this->mobile_no,
            'address' => $this->address,
        ]);
    }
}
