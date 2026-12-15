<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-tenant IRD CBMS (live invoice push) settings, edited only by the
     * platform admin. Every column is nullable or defaulted, so existing rows
     * are valid the moment the columns exist and no backfill is needed.
     *
     * cbms_password holds CIPHERTEXT (the model's 'encrypted' cast), hence
     * text rather than a short string. cbms_sync_mode is a plain string, not
     * a DB enum (MySQL-only DDL); 'realtime' is the only mode for now.
     *
     * Each column is guarded separately so a re-run after a half-applied
     * migration only adds what is missing.
     */
    public function up(): void
    {
        $columns = [
            'cbms_enabled' => fn (Blueprint $table) => $table->boolean('cbms_enabled')->default(false),
            'cbms_username' => fn (Blueprint $table) => $table->string('cbms_username', 100)->nullable(),
            'cbms_password' => fn (Blueprint $table) => $table->text('cbms_password')->nullable(),
            'cbms_sync_mode' => fn (Blueprint $table) => $table->string('cbms_sync_mode', 16)->default('realtime'),
        ];

        foreach ($columns as $name => $definition) {
            if (Schema::hasColumn('company_settings', $name)) {
                continue;
            }

            Schema::table('company_settings', $definition);
        }
    }

    public function down(): void
    {
        foreach (['cbms_sync_mode', 'cbms_password', 'cbms_username', 'cbms_enabled'] as $name) {
            if (! Schema::hasColumn('company_settings', $name)) {
                continue;
            }

            Schema::table('company_settings', function (Blueprint $table) use ($name) {
                $table->dropColumn($name);
            });
        }
    }
};
