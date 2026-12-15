<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The stored Schedule 5 "master bill" table (IRD e-billing rule 6(ङ),
     * decision D9 revised, task T-N2/T-N3). One row per issued sales invoice
     * (`sale_id`) and one per issued credit note (`sales_return_id`), kept
     * current by observers on sales, sales returns, prints and CBMS sync.
     *
     * Rows are compliance records: a cancelled or credit-noted bill stays
     * with `is_bill_active = false` and is never removed, so both document
     * FKs restrict deletes. Only issued documents get a row (drafts and
     * pending/rejected returns have no number and may still be deleted).
     *
     * Money columns are decimal(15,2) snapshots, read through
     * App\Casts\Decimal. `amount` is the Schedule 5 "Amount" column: the
     * pre-discount, pre-VAT bill value (taxable + non-taxable + export +
     * discount). User columns keep both an FK and a name snapshot so the
     * report survives a renamed or removed user.
     *
     * Plain strings, not enums, for `document_type`, `payment_method` and
     * `inactive_reason`. Index names are explicit and short (MySQL 64-char
     * cap). Brand-new table, so no backfill here; the guard makes a re-run
     * after a half-applied migration a no-op.
     */
    public function up(): void
    {
        if (Schema::hasTable('master_bills')) {
            return;
        }

        Schema::create('master_bills', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 16);
            $table->foreignId('sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->foreignId('sales_return_id')->nullable()->constrained('sales_returns')->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();

            $table->string('fiscal_year_bs', 9);
            $table->string('bill_no', 64);
            $table->string('ref_bill_no', 64)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_pan', 32)->nullable();
            $table->date('bill_date');
            $table->string('bill_date_bs', 10);

            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('taxable_amount', 15, 2)->default(0);
            $table->decimal('non_taxable_amount', 15, 2)->default(0);
            $table->decimal('export_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->decimal('vat_refund_amount', 15, 2)->default(0);

            $table->boolean('sync_with_ird')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->boolean('is_realtime')->default(false);

            $table->boolean('is_bill_printed')->default(false);
            $table->unsignedInteger('print_count')->default(0);
            $table->timestamp('first_printed_at')->nullable();
            $table->timestamp('printed_time')->nullable();
            $table->foreignId('printed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('printed_by_name')->nullable();

            $table->foreignId('entered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entered_by_name')->nullable();
            $table->timestamp('entered_at')->nullable();

            $table->string('payment_method', 20)->nullable();
            $table->string('transaction_id', 150)->nullable();

            $table->boolean('is_bill_active')->default(true);
            $table->string('inactive_reason', 20)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();

            $table->timestamps();

            $table->unique('sale_id', 'master_bills_sale_unique');
            $table->unique('sales_return_id', 'master_bills_return_unique');
            // Index before the foreign key so MySQL reuses it for the FK.
            $table->index(['branch_id', 'bill_date'], 'master_bills_branch_date_idx');
            $table->foreign('branch_id', 'master_bills_branch_id_foreign')
                ->references('id')->on('branches')->restrictOnDelete();
            $table->index(['bill_date', 'id'], 'master_bills_date_idx');
            $table->index(['fiscal_year_bs', 'bill_date'], 'master_bills_fy_date_idx');
            $table->index(['is_bill_active', 'bill_date'], 'master_bills_active_date_idx');
            $table->index('bill_no', 'master_bills_bill_no_idx');
        });
    }

    /**
     * Dropping the table drops its FKs and indexes together, which sidesteps
     * the MySQL ordering trap where a unique index leading with an FK column
     * has replaced the FK's own index.
     */
    public function down(): void
    {
        Schema::dropIfExists('master_bills');
    }
};
