<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IRD e-billing correction flow (plan ird.md, sections 4/5):
     *
     * - `sales.replaces_sale_id`: the printed bill a replacement bill
     *   corrects (after a 'correction' credit note against it). Nullable, so
     *   every existing row is valid as is and no backfill is needed. UNIQUE
     *   because a bill can be replaced once; NULLs repeat freely on both
     *   SQLite and MySQL. restrictOnDelete: the replaced bill can never be
     *   removed from under its replacement (sales are never deleted anyway).
     * - `sales_returns.credit_note_kind`: 'correction' | 'cancellation' for a
     *   credit note raised by that flow, NULL for every ordinary return. A
     *   plain string, not a native enum (MySQL-only DDL).
     *
     * Each column is guarded, so a re-run after a half-applied migration is a
     * no-op.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('sales', 'replaces_sale_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->unsignedBigInteger('replaces_sale_id')->nullable();
                $table->foreign('replaces_sale_id', 'sales_replaces_sale_id_foreign')
                    ->references('id')->on('sales')->restrictOnDelete();
                $table->unique('replaces_sale_id', 'sales_replaces_sale_id_unique');
            });
        }

        if (! Schema::hasColumn('sales_returns', 'credit_note_kind')) {
            Schema::table('sales_returns', function (Blueprint $table) {
                $table->string('credit_note_kind', 20)->nullable();
            });
        }
    }

    /**
     * On MySQL the unique index leads with the FK column and so becomes the
     * FK's backing index: the foreign key is dropped BEFORE the unique index,
     * then the column.
     */
    public function down(): void
    {
        if (Schema::hasColumn('sales_returns', 'credit_note_kind')) {
            Schema::table('sales_returns', function (Blueprint $table) {
                $table->dropColumn('credit_note_kind');
            });
        }

        if (Schema::hasColumn('sales', 'replaces_sale_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropForeign(['replaces_sale_id']);
            });

            Schema::table('sales', function (Blueprint $table) {
                $table->dropUnique('sales_replaces_sale_id_unique');
            });

            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('replaces_sale_id');
            });
        }
    }
};
