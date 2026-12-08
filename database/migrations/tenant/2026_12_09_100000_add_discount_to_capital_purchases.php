<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Capital & service purchases carry the same bill-level discount a
     * purchase does: `discount` is what the user typed (a rupee amount or a
     * percentage, per `discount_type`) and `discount_amount` is the rupee
     * discount actually taken off the subtotal. Line amounts and `total` are
     * already stored net of it.
     *
     * Existing rows default to no discount, which is exactly what they were
     * billed with. Idempotent: a column that is already there is left alone.
     */
    private const COLUMNS = ['discount', 'discount_type', 'discount_amount'];

    public function up(): void
    {
        if (! Schema::hasTable('capital_purchases')) {
            return;
        }

        Schema::table('capital_purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('capital_purchases', 'discount')) {
                $table->decimal('discount', 15, 2)->default(0)->after('nontaxable_amount');
            }

            if (! Schema::hasColumn('capital_purchases', 'discount_type')) {
                $table->string('discount_type')->default('flat')->after('discount');
            }

            if (! Schema::hasColumn('capital_purchases', 'discount_amount')) {
                $table->decimal('discount_amount', 15, 2)->default(0)->after('discount_type');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('capital_purchases')) {
            return;
        }

        $existing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('capital_purchases', $column)
        ));

        if ($existing !== []) {
            Schema::table('capital_purchases', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
