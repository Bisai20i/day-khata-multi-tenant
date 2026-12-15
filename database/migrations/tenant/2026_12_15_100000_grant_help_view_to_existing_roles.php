<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `help.view` (the Help page and user manual) is a new key. Help is for every
 * user, so it is granted to every existing role that has stored permissions.
 * The key is a frozen literal; idempotent; roles with NULL permissions are left
 * alone. Written through the query builder so no model events fire.
 */
return new class extends Migration
{
    private const GRANTED = 'help.view';

    public function up(): void
    {
        $this->eachRole(function (object $role, array $held): void {
            if (in_array(self::GRANTED, $held, true)) {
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
