<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit trail of one supplier + customer merge. The absorbed account row is
 * deleted by the merge, so its code, name and subgroup are kept here.
 */
#[Fillable([
    'customer_id', 'supplier_id', 'kept', 'survivor_account_id', 'absorbed_account_id',
    'absorbed_code', 'absorbed_name', 'absorbed_subgroup', 'lines_moved', 'nets_by_year', 'party_snapshot', 'user_id',
])]
class PartyMergeRecord extends Model
{
    protected $table = 'party_merges';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nets_by_year' => 'array',
            'party_snapshot' => 'array',
            'lines_moved' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
