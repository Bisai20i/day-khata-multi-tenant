<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `activity_log.print` / `activity_log.export` are new audit keys, so no
 * existing role holds them. Roles that can already view the activity log
 * should not lose the ability to print or export it the day this ships:
 *
 *  - activity_log.print  <- any role with activity_log.view
 *  - activity_log.export <- any role with activity_log.view
 *
 * The source key and the keys granted are frozen literals (the data-migration
 * rule): this never reads config/permissions.php. Idempotent - a key already
 * present is not added twice, and a role with no stored permissions yet
 * (NULL) is left alone. Written through the query builder so no model events
 * or activity logging fire inside tenants:migrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'permissions')) {
            return;
        }

        DB::table('roles')->whereNotNull('permissions')->orderBy('id')->each(function (object $role): void {
            $held = json_decode((string) $role->permissions, true);

            if (! is_array($held)) {
                return;
            }

            $grant = [];

            if (in_array('activity_log.view', $held, true)) {
                $grant[] = 'activity_log.print';
                $grant[] = 'activity_log.export';
            }

            $missing = array_values(array_diff($grant, $held));

            if ($missing === []) {
                return;
            }

            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values(array_merge($held, $missing))),
            ]);
        });
    }

    /**
     * Intentionally a no-op: once released, a grant written here is
     * indistinguishable from one an owner made in the role editor, so removing
     * "only ours" cannot be done safely. Dropping the keys from the catalog
     * leaves them dormant.
     */
    public function down(): void
    {
        //
    }
};
