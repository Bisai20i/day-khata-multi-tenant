<?php

namespace Database\Factories;

use App\Models\MasterBill;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds an active, unprinted, unsynced invoice row with decimal-string
 * amounts (amount = taxable + non-taxable + export + discount). `sale_id`
 * and `sales_return_id` are left null: pass the real document with
 * `->state(['sale_id' => $sale->id])` (or `sales_return_id`) so the
 * one-row-per-document unique indexes line up with an existing row.
 * `branch_id` is left null, so BelongsToBranch stamps the posting branch.
 *
 * @extends Factory<MasterBill>
 */
class MasterBillFactory extends Factory
{
    protected $model = MasterBill::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_type' => MasterBill::DOCUMENT_INVOICE,
            'sale_id' => null,
            'sales_return_id' => null,
            'fiscal_year_id' => null,
            'fiscal_year_bs' => '2083.084',
            'bill_no' => 'INV-'.fake()->unique()->numerify('######'),
            'ref_bill_no' => null,
            'customer_name' => fake()->name(),
            'customer_pan' => fake()->numerify('#########'),
            'bill_date' => '2026-12-14',
            'bill_date_bs' => '2083-08-29',
            'amount' => '1100.00',
            'discount' => '100.00',
            'taxable_amount' => '1000.00',
            'non_taxable_amount' => '0.00',
            'export_amount' => '0.00',
            'tax_amount' => '130.00',
            'total_amount' => '1130.00',
            'vat_refund_amount' => '0.00',
            'sync_with_ird' => false,
            'synced_at' => null,
            'is_realtime' => false,
            'is_bill_printed' => false,
            'print_count' => 0,
            'first_printed_at' => null,
            'printed_time' => null,
            'printed_by_user_id' => null,
            'printed_by_name' => null,
            'entered_by_user_id' => null,
            'entered_by_name' => fake()->name(),
            'entered_at' => now(),
            'payment_method' => 'cash',
            'transaction_id' => null,
            'is_bill_active' => true,
            'inactive_reason' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
        ];
    }

    public function printed(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_bill_printed' => true,
            'print_count' => 1,
            'first_printed_at' => now(),
            'printed_time' => now(),
            'printed_by_name' => fake()->name(),
        ]);
    }

    public function synced(): static
    {
        return $this->state(fn (array $attributes) => [
            'sync_with_ird' => true,
            'synced_at' => now(),
            'is_realtime' => true,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_bill_active' => false,
            'inactive_reason' => MasterBill::INACTIVE_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => 'Wrong customer',
        ]);
    }

    public function creditNote(): static
    {
        return $this->state(fn (array $attributes) => [
            'document_type' => MasterBill::DOCUMENT_CREDIT_NOTE,
            'bill_no' => 'CN-'.fake()->unique()->numerify('######'),
            'ref_bill_no' => 'INV-'.fake()->numerify('######'),
            'payment_method' => 'credit',
        ]);
    }
}
