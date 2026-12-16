<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `grace_extended_until` is what a platform owner enters. `access_ends_on`
     * and `grace_ends_on` are calculated from the trial, license and extension
     * dates (App\Support\Subscription\Subscription) so that lists and request
     * checks can compare them directly.
     */
    public function up(): void
    {
        // An earlier, unreleased version of this change added only this column.
        if (Schema::hasColumn('tenants', 'grace_ends_at')) {
            Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('grace_ends_at'));
        }

        if (Schema::hasColumn('tenants', 'access_ends_on')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->date('grace_extended_until')->nullable()->after('license_ends_at');
            $table->date('access_ends_on')->nullable()->after('grace_extended_until')->index();
            $table->date('grace_ends_on')->nullable()->after('access_ends_on')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tenants', 'access_ends_on')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['access_ends_on']);
            $table->dropIndex(['grace_ends_on']);
            $table->dropColumn(['grace_extended_until', 'access_ends_on', 'grace_ends_on']);
        });
    }
};
