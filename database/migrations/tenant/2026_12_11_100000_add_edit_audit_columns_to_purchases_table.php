<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The edit trail of a posted purchase bill (Purchase::amend()).
 *
 * Editing a bill reverses its voucher and posts a new one under the same
 * purchase number, so the superseded voucher and its Reversal stay in the
 * ledger; these columns say on the bill itself that it was edited, by whom,
 * when last, and how many times. `edited_by` follows its sibling
 * `cancelled_by`: nullable, and nulled if the user row is ever deleted.
 *
 * Every existing row has never been edited, which is exactly what the
 * defaults say (null, null, 0), so there is nothing to backfill. Idempotent:
 * a column that is already there is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchases')) {
            return;
        }

        Schema::table('purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('purchases', 'edited_at')) {
                $table->timestamp('edited_at')->nullable();
            }

            if (! Schema::hasColumn('purchases', 'edited_by')) {
                $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('purchases', 'edit_count')) {
                $table->unsignedInteger('edit_count')->default(0);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('purchases')) {
            return;
        }

        if (Schema::hasColumn('purchases', 'edited_by')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->dropConstrainedForeignId('edited_by');
            });
        }

        $existing = array_values(array_filter(
            ['edited_at', 'edit_count'],
            static fn (string $column): bool => Schema::hasColumn('purchases', $column)
        ));

        if ($existing !== []) {
            Schema::table('purchases', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
