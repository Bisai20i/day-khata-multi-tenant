<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IRD 6(gha), T-N5(a): record the user who wrote each stock movement.
 * Nullable because existing rows have no known creator and console/queue
 * writes have no logged-in user; nullOnDelete like the other audit user
 * columns (`cancelled_by`, `edited_by`). Set by ItemStockMovement's
 * `creating` hook. Idempotent: skipped when the column already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_stock_movements') || Schema::hasColumn('item_stock_movements', 'created_by')) {
            return;
        }

        Schema::table('item_stock_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('item_stock_movements') || ! Schema::hasColumn('item_stock_movements', 'created_by')) {
            return;
        }

        Schema::table('item_stock_movements', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('item_stock_movements', function (Blueprint $table) {
            $table->dropColumn('created_by');
        });
    }
};
