<?php

namespace App\Models;

use App\Casts\Decimal;
use Database\Factories\CbmsInvoiceLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One CBMS sync record per sales document: a frozen snapshot of what is sent
 * to IRD for a bill or a bill return (credit note), plus its sync state.
 *
 * These are compliance records, so a row can never be deleted through the
 * model. Status transitions and claiming are the sync service's job; this
 * class only describes the data.
 */
#[Fillable([
    'document_type', 'sale_id', 'sales_return_id',
    'invoice_number', 'invoice_date_bs', 'fiscal_year_bs',
    'buyer_name', 'buyer_pan', 'seller_pan',
    'total_sales', 'taxable_sales_vat', 'vat', 'tax_exempted_sales', 'export_sales',
    'ref_invoice_number', 'credit_note_number', 'credit_note_date_bs', 'reason_for_return',
    'status', 'claim_token', 'claimed_at', 'attempts', 'last_response_code',
    'request_payload', 'response_body', 'error_message', 'sent_at',
])]
class CbmsInvoiceLog extends Model
{
    /** @use HasFactory<CbmsInvoiceLogFactory> */
    use HasFactory;

    public const DOCUMENT_BILL = 'bill';

    public const DOCUMENT_BILL_RETURN = 'billreturn';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SYNCING = 'syncing';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_SKIPPED = 'skipped';

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new \LogicException('CBMS invoice log rows are compliance records and cannot be deleted.');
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
            'total_sales' => Decimal::class.':2',
            'taxable_sales_vat' => Decimal::class.':2',
            'vat' => Decimal::class.':2',
            'tax_exempted_sales' => Decimal::class.':2',
            'export_sales' => Decimal::class.':2',
            'attempts' => 'integer',
            'last_response_code' => 'integer',
            'request_payload' => 'array',
            'claimed_at' => 'datetime',
            'sent_at' => 'datetime',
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
     * @param  Builder<CbmsInvoiceLog>  $query
     * @return Builder<CbmsInvoiceLog>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * @param  Builder<CbmsInvoiceLog>  $query
     * @return Builder<CbmsInvoiceLog>
     */
    public function scopeNeedingReview(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEEDS_REVIEW);
    }
}
