<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Items list export (`items.export`): the Admin and Manager roles of an EXISTING tenant
 * get the new key.
 *
 * A new tenant's Admin is seeded with every grantable key, so it already holds
 * it. An existing tenant's Admin holds the frozen JSON list it was given at its
 * own rollout (Manager likewise), so without this neither would see the Export button until the
 * owner edited the role. Only roles with slug `admin` or `manager` are touched;
 * Cashier and custom roles are left for the owner.
 *
 * The key is a frozen literal (the data-migration rule): this never reads
 * config/permissions.php. Idempotent - a key already present is not added
 * twice, a missing role or one with no stored permissions yet (NULL,
 * which RoleBackfill fills later) is left alone. Written through the query
 * builder so no model events or activity logging fire inside tenants:migrate.
 */
return new class extends Migration
{
    private const KEY = 'items.export';

    private const SLUGS = ['admin', 'manager'];

    public function up(): void
    {
        $this->eachGrantedRole(function (object $role, array $held): void {
            if (in_array(self::KEY, $held, true)) {
                return;
            }

            $this->store($role, array_values(array_merge($held, [self::KEY])));
        });
    }

    public function down(): void
    {
        $this->eachGrantedRole(function (object $role, array $held): void {
            $kept = array_values(array_diff($held, [self::KEY]));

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
