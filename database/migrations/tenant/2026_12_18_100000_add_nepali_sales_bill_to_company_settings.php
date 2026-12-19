<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-tenant "Nepali sales bill" switch. NOT NULL with a default of false,
     * so existing rows are valid without a backfill. Guarded so a re-run after
     * a half-applied migration is a no-op.
     */
    public function up(): void
    {
        if (Schema::hasColumn('company_settings', 'nepali_sales_bill_enabled')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table) {
            $table->boolean('nepali_sales_bill_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('company_settings', 'nepali_sales_bill_enabled')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table) {
            $table->dropColumn('nepali_sales_bill_enabled');
        });
    }
};
