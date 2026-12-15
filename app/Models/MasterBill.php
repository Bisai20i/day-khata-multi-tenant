<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\MasterBillFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One stored Schedule 5 (IRD rule 6(ङ)) row: a snapshot of an issued sales
 * invoice or an issued credit note, with its print, sync and active state.
 *
 * These are compliance records. A cancelled, replaced or credit-noted bill
 * stays listed with `is_bill_active = false`; a row is never deleted. Keeping
 * the snapshot current is the observers' job; this class only describes the
 * data. Code that looks a row up to update it should query
 * withoutGlobalScopes() so a branch-restricted user's scope cannot hide the
 * existing row and cause a duplicate insert.
 */
#[Fillable([
    'document_type', 'sale_id', 'sales_return_id', 'branch_id', 'fiscal_year_id',
    'fiscal_year_bs', 'bill_no', 'ref_bill_no', 'customer_name', 'customer_pan',
    'bill_date', 'bill_date_bs',
    'amount', 'discount', 'taxable_amount', 'non_taxable_amount', 'export_amount',
    'tax_amount', 'total_amount', 'vat_refund_amount',
    'sync_with_ird', 'synced_at', 'is_realtime',
    'is_bill_printed', 'print_count', 'first_printed_at', 'printed_time',
    'printed_by_user_id', 'printed_by_name',
    'entered_by_user_id', 'entered_by_name', 'entered_at',
    'payment_method', 'transaction_id',
    'is_bill_active', 'inactive_reason', 'cancelled_at', 'cancel_reason',
])]
class MasterBill extends Model
{
    use BelongsToBranch;

    /** @use HasFactory<MasterBillFactory> */
    use HasFactory;

    public const DOCUMENT_INVOICE = 'invoice';

    public const DOCUMENT_CREDIT_NOTE = 'credit_note';

    /** The bill (or credit note) was cancelled outright. */
    public const INACTIVE_CANCELLED = 'cancelled';

    /** The bill was fully reversed by a credit note. */
    public const INACTIVE_CREDIT_NOTED = 'credit_noted';

    /** The bill was superseded by a replacement bill (correction flow). */
    public const INACTIVE_REPLACED = 'replaced';

    protected static function booted(): void
    {
        static::saving(function (MasterBill $bill): void {
            if ($bill->sale_id !== null && $bill->sales_return_id !== null) {
                throw new LogicException('A master bill row belongs to either a sale or a sales return, not both.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Master bill rows are Schedule 5 compliance records and cannot be deleted.');
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'sales_return_id' => 'integer',
            'branch_id' => 'integer',
            'fiscal_year_id' => 'integer',
            'bill_date' => 'date:Y-m-d',
            'amount' => Decimal::class.':2',
            'discount' => Decimal::class.':2',
            'taxable_amount' => Decimal::class.':2',
            'non_taxable_amount' => Decimal::class.':2',
            'export_amount' => Decimal::class.':2',
            'tax_amount' => Decimal::class.':2',
            'total_amount' => Decimal::class.':2',
            'vat_refund_amount' => Decimal::class.':2',
            'sync_with_ird' => 'boolean',
            'synced_at' => 'datetime',
            'is_realtime' => 'boolean',
            'is_bill_printed' => 'boolean',
            'print_count' => 'integer',
            'first_printed_at' => 'datetime',
            'printed_time' => 'datetime',
            'printed_by_user_id' => 'integer',
            'entered_by_user_id' => 'integer',
            'entered_at' => 'datetime',
            'is_bill_active' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<SalesReturn, $this>
     */
    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function printedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by_user_id');
    }

    /**
     * Currently active bills only. For Schedule 5 totals: the listed rows
     * must keep inactive bills visible and flagged (rule 6(ज)), so never
     * apply this to a query whose rows are shown or exported.
     *
     * @param  Builder<MasterBill>  $query
     * @return Builder<MasterBill>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('is_bill_active'), true);
    }
}
