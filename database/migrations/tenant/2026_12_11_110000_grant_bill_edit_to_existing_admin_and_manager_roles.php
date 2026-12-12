<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Editing a posted Sales / Purchase bill (`sales.edit`, `purchases.edit`): the
 * Admin and Manager roles of an EXISTING tenant get the two new keys.
 *
 * A new tenant's Admin is seeded with every grantable key and its Manager from
 * RoleTemplates, so they already hold them. An existing tenant's Admin and
 * Manager hold the frozen JSON list they were given at their own rollout, so
 * without this only the owner would see the Edit button until the role was
 * edited by hand. Only roles with slug `admin` or `manager` are touched;
 * Cashier and custom roles are left for the owner.
 *
 * The keys are frozen literals (the data-migration rule): this never reads
 * config/permissions.php. Idempotent - a key already present is not added
 * twice, a missing role or one with no stored permissions yet (NULL, which
 * RoleBackfill fills later) is left alone. Written through the query builder so
 * no model events or activity logging fire inside tenants:migrate.
 */
return new class extends Migration
{
    private const KEYS = ['sales.edit', 'purchases.edit'];

    private const SLUGS = ['admin', 'manager'];

    public function up(): void
    {
        $this->eachGrantedRole(function (object $role, array $held): void {
            $missing = array_values(array_diff(self::KEYS, $held));

            if ($missing === []) {
                return;
            }

            $this->store($role, array_values(array_merge($held, $missing)));
        });
    }

    public function down(): void
    {
        $this->eachGrantedRole(function (object $role, array $held): void {
            $kept = array_values(array_diff($held, self::KEYS));

            if (count($kept) === count($held)) {
                return;
            }

            $this->store($role, $kept);
        });
    }

    /**
     * @param  Closure(object, list<mixed>): void  $callback
     */
    private function eachGrantedRole(Closure $callback): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'permissions')) {
            return;
        }

        DB::table('roles')
            ->whereIn('slug', self::SLUGS)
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
