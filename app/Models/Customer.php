<?php

namespace App\Models;

use App\Models\Concerns\GuardsAgainstDeletion;
use App\Models\Concerns\HasLedgerAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable(['account_id', 'area_id', 'name', 'address', 'mobile_no', 'email', 'tpin', 'citizenship', 'is_walk_in', 'invoicing_mode'])]
class Customer extends Model
{
    use GuardsAgainstDeletion, HasFactory, HasLedgerAccount;

    /** @var list<string> */
    public const INVOICING_MODES = ['full', 'abbreviated', 'both'];

    /**
     * Every table with a `customer_id` column => label used in the refusal
     * message (IRD 6(kha)/6(ta): a party on an issued or posted record must stay).
     * Read with DB::table so no branch scope hides another branch's document
     * and soft-deleted / cancelled / pending / rejected rows still count.
     * sales_returns.customer_id is nullOnDelete, so it would otherwise silently
     * strip the party from an unlinked credit note instead of failing.
     *
     * @var array<string, string>
     */
    private const DOCUMENT_REFERENCES = [
        'sales' => 'sales',
        'sales_returns' => 'sales returns (credit notes)',
        'quotations' => 'quotations',
        'receipts' => 'receipts',
        'capital_sales' => 'capital sales',
        'party_merges' => 'party merge records',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_walk_in' => 'boolean',
        ];
    }

    /**
     * The reason this customer cannot be deleted right now, or null when it is
     * unused. Mirrors Account::deletionBlocker() but cannot call it: that one
     * counts the customer's own row as a reference to the account.
     */
    public function deletionBlocker(): ?string
    {
        if ($this->getRawOriginal('is_walk_in')) {
            return 'The walk-in customer cannot be deleted.';
        }

        if (! $this->exists) {
            return null;
        }

        $schema = DB::getSchemaBuilder();

        foreach (self::DOCUMENT_REFERENCES as $table => $label) {
            if ($schema->hasTable($table)
                && $schema->hasColumn($table, 'customer_id')
                && DB::table($table)->where('customer_id', $this->getKey())->exists()) {
                return "This customer is used by {$label} and cannot be deleted. Records issued to a customer are legal records that must stay.";
            }
        }

        // The customer's ledger account: ANY line counts (opening balance,
        // cancelled, other branches) - hasAnyLedgerLine() reads unrestricted.
        $account = $this->account_id ? Account::query()->find($this->account_id) : null;

        if ($account !== null && $account->hasAnyLedgerLine()) {
            return 'This customer has ledger entries (including opening balance) and cannot be deleted.';
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This customer cannot be deleted.';
    }

    protected function ledgerAccountSubgroupName(): string
    {
        return 'Sundry Debtors';
    }

    /**
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The one protected, always-available customer for a sale where nobody
     * bothers to record who the buyer was (audit section 3 "Sales", ported
     * from legacy's `DefaultMainAccountSeeder.php:60-77`). Seeded for every
     * tenant - fresh ones by TenantDatabaseSeeder, existing ones by the
     * 2026_09_14_120000 data migration - so this returns null only if
     * neither has run yet, which callers treat the same as "no default".
     */
    public static function walkIn(): ?self
    {
        return static::where('is_walk_in', true)->first();
    }
}
