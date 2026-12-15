<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IRD decision D5 (ird.md): an order-level export flag on sales.
     *
     * An export sale is a zero-rated sale: Sale::issue() forces every line
     * non-taxable (exactly like a PAN bill), so VAT is 0 and the whole amount
     * lands in `nontaxable_amount`; the flag only marks that amount as export
     * sales for the books and CBMS. Every existing bill is a domestic sale,
     * so the NOT NULL default false is the backfill. Guarded, so a re-run
     * after a half-applied migration is a no-op.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('sales', 'is_export')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->boolean('is_export')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'is_export')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('is_export');
            });
        }
    }
};
