<?php

namespace App\Models;

use App\Enums\TenantStatus;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Subscription\Subscription;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

#[Fillable(['company_name', 'status', 'suspended_at', 'trial_ends_at', 'license_starts_at', 'license_ends_at', 'grace_extended_until', 'contact_email', 'enabled_modules'])]
class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'suspended_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'license_starts_at' => 'date',
            'license_ends_at' => 'date',
            'grace_extended_until' => 'date',
            'access_ends_on' => 'date',
            'grace_ends_on' => 'date',
            'enabled_modules' => 'array',
        ];
    }

    /**
     * Default `enabled_modules` for tenants created without an explicit list
     * (tests, tinker, seeders). The central create form always sends an
     * explicit list, and an explicit empty list is honoured (core only), so
     * the default applies only when the attribute was never set. At `creating`
     * time the column is a real attribute (stancl's data-column encoding runs
     * after this listener), so array_key_exists on the raw attributes is exact.
     */
    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            if (! array_key_exists('enabled_modules', $tenant->getAttributes())) {
                $tenant->enabled_modules = config('permissions.default_modules', []);
            }
        });

        static::saving(function (Tenant $tenant): void {
            $tenant->syncSubscriptionDates();
        });
    }

    /**
     * The module keys this tenant is entitled to, always including `core` and
     * every transitive dependency (`pos` implies `sales`).
     *
     * Fail-closed: a NULL `enabled_modules` (row never backfilled) means core
     * only, never "everything". Existing tenants are backfilled with all
     * modules by the migration, so NULL is only reachable by a deliberate or
     * broken write. A JSON column on the tenant row beats a pivot table here:
     * the tenant is already loaded on every request, so entitlement checks
     * cost zero extra queries.
     *
     * Not memoized: the row can change mid-request (central edits) and
     * resolveModules() is a cheap in-memory computation.
     *
     * @return array<int, string>
     */
    public function entitledModules(): array
    {
        $enabled = $this->enabled_modules;

        return PermissionCatalog::resolveModules(is_array($enabled) ? $enabled : []);
    }

    /**
     * Whether the tenant is entitled to the given module key. `core` is
     * always true; unknown keys are false.
     */
    public function hasModule(string $module): bool
    {
        return in_array($module, $this->entitledModules(), true);
    }

    /**
     * Whether this tenant's trial period is over. The end date is inclusive:
     * the trial runs for the whole of trial_ends_at's calendar day and is over
     * from the next one (app timezone, Asia/Kathmandu). Says nothing about
     * access on its own - a license end date takes precedence, and the grace
     * period follows; use subscription() for that.
     */
    public function isTrialExpired(): bool
    {
        if ($this->trial_ends_at === null) {
            return false;
        }

        return now()->startOfDay()->greaterThan($this->trial_ends_at->copy()->startOfDay());
    }

    /**
     * Whether this tenant's license period is over. The end date is
     * inclusive: the license is still valid for the whole of license_ends_at
     * and expires from the next calendar day (app timezone, Asia/Kathmandu).
     * When set, license_ends_at is the access end that starts the grace
     * period; see subscription().
     */
    public function isLicenseExpired(): bool
    {
        if ($this->license_ends_at === null) {
            return false;
        }

        return now()->startOfDay()->greaterThan($this->license_ends_at->copy()->startOfDay());
    }

    public function subscription(): Subscription
    {
        return Subscription::of($this);
    }

    /**
     * Tenants past their access end but still inside the grace period.
     *
     * @param  Builder<Tenant>  $query
     * @return Builder<Tenant>
     */
    public function scopeInGrace(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query->where('access_ends_on', '<', $today)->where('grace_ends_on', '>=', $today);
    }

    /**
     * Tenants past their grace period, so read-only.
     *
     * @param  Builder<Tenant>  $query
     * @return Builder<Tenant>
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('grace_ends_on', '<', now()->toDateString());
    }

    /**
     * Recalculates the stored dates of every tenant, after the default grace
     * days change.
     */
    public static function recalculateSubscriptionDates(): void
    {
        $graceDays = PlatformSetting::graceDays();

        // Locked, so a date saved meanwhile is not overwritten with the old one.
        static::query()->lockForUpdate()->chunkById(200, function (Collection $tenants) use ($graceDays): void {
            foreach ($tenants as $tenant) {
                static::query()->whereKey($tenant->getKey())->toBase()
                    ->update(Subscription::storedDatesFor($tenant, $graceDays));
            }
        });
    }

    /**
     * Keeps access_ends_on and grace_ends_on in step with the dates they come
     * from. A change of access end starts a new period, so an extension of the
     * old one is cleared unless the same save sets a new one.
     */
    private function syncSubscriptionDates(): void
    {
        $stale = ! $this->exists
            || $this->isDirty(['trial_ends_at', 'license_ends_at', 'grace_extended_until'])
            || ($this->access_ends_on === null && Subscription::accessEndFor($this) !== null);

        if (! $stale) {
            return;
        }

        if ($this->exists
            && ! $this->isDirty('grace_extended_until')
            && $this->access_ends_on?->toDateString() !== Subscription::accessEndFor($this)) {
            $this->grace_extended_until = null;
        }

        // Written past the date cast, which would store a time of day on SQLite
        // and break the plain date comparisons made on these columns.
        foreach (Subscription::storedDatesFor($this) as $column => $date) {
            $this->attributes[$column] = $date;
        }
    }

    /**
     * Whether this tenant's own database actually exists on disk/server,
     * independent of what the `status` column claims. A tenant can end up
     * Active with no database behind it (e.g. an interrupted provisioning
     * run from before this check existed) - status alone isn't trustworthy
     * enough to gate a database connection attempt on. Delegates to the
     * driver-specific TenantDatabaseManager (SQLiteDatabaseManager checks
     * the file exists; MySQL/Postgres managers query the server), the same
     * one DatabaseTenancyBootstrapper itself uses in local environments.
     */
    public function databaseExists(): bool
    {
        return $this->database()->manager()->databaseExists($this->database()->getName());
    }

    /**
     * Whether provisioning still has work to do: it never finished, or the
     * database is gone. False for an active or suspended tenant with a working
     * database, which provisioning must never touch. `provisioning_incomplete`
     * is set and cleared by the provisioning run itself (App\Jobs\ProvisionTenant).
     */
    public function needsProvisioning(): bool
    {
        return $this->status === TenantStatus::Provisioning
            || $this->provisioning_incomplete
            || ! $this->databaseExists();
    }

    /**
     * Columns that live as real columns on the `tenants` table rather than
     * being swept into the `data` JSON column by the VirtualColumn trait.
     *
     * @return array<int, string>
     */
    public static function getCustomColumns(): array
    {
        return [
            'id',
            'company_name',
            'status',
            'suspended_at',
            'trial_ends_at',
            'license_starts_at',
            'license_ends_at',
            'grace_extended_until',
            'access_ends_on',
            'grace_ends_on',
            'contact_email',
            'enabled_modules',
        ];
    }
}
