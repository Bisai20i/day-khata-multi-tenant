<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit-trail columns for IRD Phase 2 (T-L1/T-L2): the before-image of an
     * update or delete (`old_values`), where the change came from
     * (`ip_address`, `user_agent`, `source`) and the actor's name frozen at
     * write time (`user_name`, so the trail survives the user being renamed or
     * deleted - user_id is nullOnDelete). All nullable: rows written before
     * this migration have no honest answer, and inventing one would falsify the
     * log. No backfill. `ip_address` is 45 characters to fit a full IPv6
     * literal. Each column is guarded so a re-run after a half-applied
     * migration is a no-op.
     */
    private const COLUMNS = ['old_values', 'ip_address', 'user_agent', 'source', 'user_name'];

    public function up(): void
    {
        if (! Schema::hasColumn('activity_logs', 'old_values')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->json('old_values')->nullable();
            });
        }

        if (! Schema::hasColumn('activity_logs', 'ip_address')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->string('ip_address', 45)->nullable();
            });
        }

        if (! Schema::hasColumn('activity_logs', 'user_agent')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->string('user_agent', 255)->nullable();
            });
        }

        if (! Schema::hasColumn('activity_logs', 'source')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->string('source', 100)->nullable();
            });
        }

        if (! Schema::hasColumn('activity_logs', 'user_name')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->string('user_name', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::COLUMNS) as $column) {
            if (Schema::hasColumn('activity_logs', $column)) {
                Schema::table('activity_logs', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
