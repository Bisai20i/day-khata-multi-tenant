<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-tenant IRD e-billing mode. NOT NULL with a default of false, so every
     * existing row is valid the moment the column exists and no backfill is
     * needed. Guarded so a re-run after a half-applied migration is a no-op.
     */
    public function up(): void
    {
        if (Schema::hasColumn('company_settings', 'ird_mode_enabled')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table) {
            $table->boolean('ird_mode_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('company_settings', 'ird_mode_enabled')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table) {
            $table->dropColumn('ird_mode_enabled');
        });
    }
};
