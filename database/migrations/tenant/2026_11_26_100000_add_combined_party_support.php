<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Combined supplier + customer parties. A merged party is ONE accounts row
 * referenced by both a customers row and a suppliers row, flagged with
 * accounts.is_combined_party; party_merges is the audit trail of each merge
 * (the absorbed account row is deleted, so its code / name are kept here).
 *
 * Additive and idempotent: every step is guarded, and the backfill only
 * flags accounts that already sit under both a customer and a supplier.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accounts') && ! Schema::hasColumn('accounts', 'is_combined_party')) {
            Schema::table('accounts', function (Blueprint $table): void {
                $table->boolean('is_combined_party')->default(false);
                $table->index('is_combined_party', 'accounts_combined_party_idx');
            });
        }

        if (Schema::hasTable('accounts') && Schema::hasTable('customers') && Schema::hasTable('suppliers')) {
            DB::table('accounts')
                ->where('is_combined_party', false)
                ->whereIn('id', DB::table('customers')->select('account_id')->whereNotNull('account_id'))
                ->whereIn('id', DB::table('suppliers')->select('account_id')->whereNotNull('account_id'))
                ->update(['is_combined_party' => true]);
        }

        if (! Schema::hasTable('party_merges')) {
            Schema::create('party_merges', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('customer_id');
                $table->unsignedBigInteger('supplier_id');
                $table->string('kept', 10);
                $table->unsignedBigInteger('survivor_account_id');
                $table->unsignedBigInteger('absorbed_account_id');
                $table->string('absorbed_code');
                $table->string('absorbed_name');
                $table->string('absorbed_subgroup')->nullable();
                $table->unsignedInteger('lines_moved');
                $table->json('nets_by_year')->nullable();
                $table->json('party_snapshot')->nullable(); // both party rows' contact details before the merge
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();

                $table->index('customer_id', 'party_merges_customer_idx');
                $table->index('supplier_id', 'party_merges_supplier_idx');
                $table->index('survivor_account_id', 'party_merges_survivor_idx');
            });
        } elseif (! Schema::hasColumn('party_merges', 'party_snapshot')) {
            Schema::table('party_merges', function (Blueprint $table): void {
                $table->json('party_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('party_merges');

        if (Schema::hasTable('accounts') && Schema::hasColumn('accounts', 'is_combined_party')) {
            Schema::table('accounts', function (Blueprint $table): void {
                $table->dropIndex('accounts_combined_party_idx');
            });

            Schema::table('accounts', function (Blueprint $table): void {
                $table->dropColumn('is_combined_party');
            });
        }
    }
};
