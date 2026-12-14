<?php

namespace App\Models;

use App\Models\Concerns\GuardsAgainstDeletion;
use App\Models\Concerns\HasLedgerAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable(['account_id', 'area_id', 'name', 'address', 'mobile_no', 'email', 'tpin', 'is_vat_registered'])]
class Supplier extends Model
{
    use GuardsAgainstDeletion, HasFactory, HasLedgerAccount;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Drives the default state of Purchases/Create.vue's PAN /
            // non-VAT toggle: a supplier who is not VAT registered can only
            // issue a PAN bill, so a purchase against them opens with
            // force_non_taxable already checked.
            'is_vat_registered' => 'boolean',
        ];
    }

    protected function ledgerAccountSubgroupName(): string
    {
        return 'Sundry Creditors';
    }

    /**
     * Tables whose supplier_id ties a supplier to a legal document or payment,
     * mapped to the wording used in the refusal message. Read with DB::table so
     * no branch or fiscal-year scope can hide a row that still references the
     * supplier (purchase_returns.supplier_id is nullOnDelete, so an unlinked
     * debit note would silently lose its party).
     *
     * @var array<string, string>
     */
    private const DOCUMENT_REFERENCES = [
        'purchases' => 'purchase bills',
        'purchase_returns' => 'purchase returns (debit notes)',
        'payments' => 'payments',
        'capital_purchases' => 'capital purchases',
        'capital_purchase_settlements' => 'capital purchase settlements',
        'party_merges' => 'party merge records',
    ];

    /**
     * The reason this supplier cannot be deleted right now, or null when it is
     * unused (IRD 6(kha)/6(ta): a party on a posted document is never removed).
     * Any document row counts - posted, cancelled or reversed, any branch or
     * fiscal year - as does any ledger line on the supplier's account,
     * opening-balance lines included.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        $schema = DB::getSchemaBuilder();

        foreach (self::DOCUMENT_REFERENCES as $table => $label) {
            if ($schema->hasTable($table)
                && $schema->hasColumn($table, 'supplier_id')
                && DB::table($table)->where('supplier_id', $this->getKey())->exists()) {
                return "This supplier is referenced by {$label} and cannot be deleted.";
            }
        }

        // Account::deletionBlocker() is not reused whole: it also refuses any account a
        // supplier row points at, which would always block. Only its ledger-line check applies.
        if ($this->account_id && $this->account?->hasAnyLedgerLine()) {
            return 'This supplier has ledger entries (including opening balance or payments) and cannot be deleted.';
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This supplier cannot be deleted.';
    }

    /**
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }
}
