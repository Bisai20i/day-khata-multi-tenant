<?php

namespace Database\Factories;

use App\Models\CbmsInvoiceLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a pending bill log with decimal-string amounts. `sale_id` and
 * `sales_return_id` are left null: pass the real document with
 * `->state(['sale_id' => $sale->id])` (or `sales_return_id`) so the
 * one-log-per-document unique indexes line up with an existing row.
 *
 * @extends Factory<CbmsInvoiceLog>
 */
class CbmsInvoiceLogFactory extends Factory
{
    protected $model = CbmsInvoiceLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_type' => CbmsInvoiceLog::DOCUMENT_BILL,
            'sale_id' => null,
            'sales_return_id' => null,
            'invoice_number' => 'INV-'.fake()->unique()->numerify('######'),
            'invoice_date_bs' => '2083-08-29',
            'fiscal_year_bs' => '2083.084',
            'buyer_name' => fake()->name(),
            'buyer_pan' => fake()->numerify('#########'),
            'seller_pan' => '999999999',
            'total_sales' => '1130.00',
            'taxable_sales_vat' => '1000.00',
            'vat' => '130.00',
            'tax_exempted_sales' => '0.00',
            'export_sales' => '0.00',
            'ref_invoice_number' => null,
            'credit_note_number' => null,
            'credit_note_date_bs' => null,
            'reason_for_return' => null,
            'status' => CbmsInvoiceLog::STATUS_PENDING,
            'claim_token' => null,
            'claimed_at' => null,
            'attempts' => 0,
            'last_response_code' => null,
            'request_payload' => null,
            'response_body' => null,
            'error_message' => null,
            'sent_at' => null,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CbmsInvoiceLog::STATUS_SENT,
            'attempts' => 1,
            'last_response_code' => 200,
            'response_body' => '{"code":200}',
            'sent_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CbmsInvoiceLog::STATUS_FAILED,
            'attempts' => 1,
            'error_message' => 'Connection timed out',
        ]);
    }

    public function needsReview(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CbmsInvoiceLog::STATUS_NEEDS_REVIEW,
            'attempts' => 1,
            'last_response_code' => 101,
            'error_message' => 'Duplicate invoice reported by CBMS; confirm with IRD.',
        ]);
    }

    public function billReturn(): static
    {
        return $this->state(fn (array $attributes) => [
            'document_type' => CbmsInvoiceLog::DOCUMENT_BILL_RETURN,
            'ref_invoice_number' => 'INV-'.fake()->numerify('######'),
            'credit_note_number' => 'CN-'.fake()->unique()->numerify('######'),
            'credit_note_date_bs' => '2083-08-29',
            'reason_for_return' => 'Goods returned',
        ]);
    }
}
