<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'invoicing_mode')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->string('invoicing_mode', 20)->nullable()->after('is_walk_in');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'invoicing_mode')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropColumn('invoicing_mode');
            });
        }
    }
};
