<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IRD rules 6(च) want a print log to say from where and how each copy was
     * produced. Both columns are nullable: rows written before this migration
     * (and prints made outside a web request) have no answer, and inventing one
     * would falsify the audit trail. `ip_address` is 45 characters so it fits a
     * full IPv6 literal; `method` is a plain string ('pdf', 'email', 'pos'),
     * not an enum, so adding a method never needs another migration. Each
     * column is guarded so a re-run after a half-applied migration is a no-op.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('print_logs', 'ip_address')) {
            Schema::table('print_logs', function (Blueprint $table) {
                $table->string('ip_address', 45)->nullable();
            });
        }

        if (! Schema::hasColumn('print_logs', 'method')) {
            Schema::table('print_logs', function (Blueprint $table) {
                $table->string('method', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('print_logs', 'method')) {
            Schema::table('print_logs', function (Blueprint $table) {
                $table->dropColumn('method');
            });
        }

        if (Schema::hasColumn('print_logs', 'ip_address')) {
            Schema::table('print_logs', function (Blueprint $table) {
                $table->dropColumn('ip_address');
            });
        }
    }
};
