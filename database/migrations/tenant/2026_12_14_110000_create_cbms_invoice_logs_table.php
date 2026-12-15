<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One CBMS sync record per sales document (IRD CBMS integration). A row
     * is a frozen snapshot of what was (or will be) sent for either a bill
     * (`sale_id`) or a bill return / credit note (`sales_return_id`), plus the
     * sync state machine: status, claim token, attempts and the raw
     * request/response for audit.
     *
     * `status` and `document_type` are plain strings, not enums, so adding a
     * state never needs another migration. A unique index on each FK column
     * enforces one log per document (NULLs do not collide, so a bill row and a
     * return row can coexist). Brand-new table, so no backfill is needed. The
     * guard makes a re-run after a half-applied migration a no-op.
     */
    public function up(): void
    {
        if (Schema::hasTable('cbms_invoice_logs')) {
            return;
        }

        Schema::create('cbms_invoice_logs', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 16);
            $table->foreignId('sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->foreignId('sales_return_id')->nullable()->constrained('sales_returns')->restrictOnDelete();

            $table->string('invoice_number', 64);
            $table->string('invoice_date_bs', 10);
            $table->string('fiscal_year_bs', 9);
            $table->string('buyer_name')->nullable();
            $table->string('buyer_pan', 32)->nullable();
            $table->string('seller_pan', 32)->nullable();

            $table->decimal('total_sales', 15, 2)->default(0);
            $table->decimal('taxable_sales_vat', 15, 2)->default(0);
            $table->decimal('vat', 15, 2)->default(0);
            $table->decimal('tax_exempted_sales', 15, 2)->default(0);
            $table->decimal('export_sales', 15, 2)->default(0);

            $table->string('ref_invoice_number', 64)->nullable();
            $table->string('credit_note_number', 64)->nullable();
            $table->string('credit_note_date_bs', 10)->nullable();
            $table->string('reason_for_return', 255)->nullable();

            $table->string('status', 20)->default('pending');
            $table->string('claim_token', 64)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_response_code')->nullable();
            $table->json('request_payload')->nullable();
            $table->text('response_body')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique('sale_id', 'cbms_logs_sale_unique');
            $table->unique('sales_return_id', 'cbms_logs_return_unique');
            $table->index('status', 'cbms_logs_status_index');
        });
    }

    /**
     * Dropping the table drops its FKs and indexes together, which sidesteps
     * the MySQL ordering trap where a unique index leading with an FK column
     * has replaced the FK's own index.
     */
    public function down(): void
    {
        Schema::dropIfExists('cbms_invoice_logs');
    }
};
