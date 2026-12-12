<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit columns for editing a posted sale (Sale::amend(): reverse and
     * repost under the same invoice number). `edited_at`/`edited_by` record
     * the latest edit and `edit_count` how many there have been; the
     * superseded vouchers stay in the ledger and each edit also writes an
     * 'edited' ActivityLog row with the previous lines.
     *
     * Additive only. Existing rows were never edited, so NULL/NULL/0 is
     * exactly right for them and nothing needs backfilling. `edited_by`
     * follows `cancelled_by` (nullOnDelete). Idempotent: a column that is
     * already there is left alone.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        if (! Schema::hasColumn('sales', 'edited_at')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->timestamp('edited_at')->nullable();
            });
        }

        if (! Schema::hasColumn('sales', 'edited_by')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('sales', 'edit_count')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->unsignedInteger('edit_count')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        if (Schema::hasColumn('sales', 'edited_by')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropConstrainedForeignId('edited_by');
            });
        }

        foreach (['edited_at', 'edit_count'] as $column) {
            if (Schema::hasColumn('sales', $column)) {
                Schema::table('sales', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
