<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Capital sales and capital & service purchases carry the same signed
     * Round Off a sale or purchase does (+ adds to the bill, - reduces it).
     * It is held separately and already INCLUDED in `total`, so every report
     * that reads `total` keeps reading the amount actually payable.
     *
     * Existing rows default to 0.00, which is exactly what they were billed
     * with. Idempotent: a column that is already there is left alone.
     */
    public function up(): void
    {
        foreach (['capital_sales', 'capital_purchases'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'round_off')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->decimal('round_off', 15, 2)->default(0)->after('total');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['capital_sales', 'capital_purchases'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'round_off')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('round_off');
                });
            }
        }
    }
};
