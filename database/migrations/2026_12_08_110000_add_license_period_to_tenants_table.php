<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('tenants', 'license_starts_at') && Schema::hasColumn('tenants', 'license_ends_at')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table) {
            if (! Schema::hasColumn('tenants', 'license_starts_at')) {
                $table->date('license_starts_at')->nullable()->after('trial_ends_at');
            }

            if (! Schema::hasColumn('tenants', 'license_ends_at')) {
                $table->date('license_ends_at')->nullable()->after('license_starts_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $columns = array_values(array_filter(
            ['license_starts_at', 'license_ends_at'],
            fn (string $column): bool => Schema::hasColumn('tenants', $column),
        ));

        if ($columns === []) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
    }
};
