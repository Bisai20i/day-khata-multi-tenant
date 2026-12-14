<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `sales.correct` (correct an issued sales bill: credit note plus replacement
 * bill) is a new key, so no existing role holds it. Roles that may already edit
 * a posted bill should not lose the ability to correct one the day this ships:
 *
 *  - sales.correct <- any role with sales.edit
 *
 * The source key and the key granted are frozen literals (the data-migration
 * rule): this never reads config/permissions.php. Idempotent - a key already
 * present is not added twice, and a role with no stored permissions yet (NULL)
 * is left alone. Written through the query builder so no model events or
 * activity logging fire inside tenants:migrate.
 */
return new class extends Migration
{
    private const SOURCE = 'sales.edit';

    private const GRANTED = 'sales.correct';

    public function up(): void
    {
        $this->eachRole(function (object $role, array $held): void {
            if (! in_array(self::SOURCE, $held, true) || in_array(self::GRANTED, $held, true)) {
                return;
            }

            $this->store($role, array_values(array_merge($held, [self::GRANTED])));
        });
    }

    /**
     * Removes the key from every role that holds it: once the release is rolled
     * back the key no longer exists in the catalog, so a stored copy is dead.
     */
    public function down(): void
    {
        $this->eachRole(function (object $role, array $held): void {
            $kept = array_values(array_diff($held, [self::GRANTED]));

            if (count($kept) === count($held)) {
                return;
            }

            $this->store($role, $kept);
        });
    }

    /**
     * @param  Closure(object, list<mixed>): void  $callback
     */
    private function eachRole(Closure $callback): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'permissions')) {
            return;
        }

        DB::table('roles')
            ->whereNotNull('permissions')
            ->orderBy('id')
            ->each(function (object $role) use ($callback): void {
                $held = json_decode((string) $role->permissions, true);

                if (! is_array($held)) {
                    return;
                }

                $callback($role, array_values($held));
            });
    }

    /**
     * @param  list<string>  $permissions
     */
    private function store(object $role, array $permissions): void
    {
        DB::table('roles')->where('id', $role->id)->update([
            'permissions' => json_encode($permissions),
        ]);
    }
};
