<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Stancl\Tenancy\Jobs\MigrateDatabase;
use Throwable;

/**
 * The whole provisioning of a tenant: create its database, migrate it, seed it
 * and create its first admin. Safe to run again after a failure at any point:
 * an existing database is kept and only what is missing is added. Nothing is
 * ever dropped or emptied (tenant records must be retained, IRD).
 *
 * Only one run per tenant at a time, held by a lock rather than inferred from
 * the provisioning.failed log: a run longer than the queue's retry_after can be
 * logged as failed by a second worker while the first is still working. A run
 * that finds the tenant already finished (a job queued twice) does nothing.
 *
 * Not recoverable here: MySQL commits each DDL statement on its own, so a
 * migration that stopped halfway leaves its tables behind without being
 * recorded, and every retry fails on it ("table already exists") until someone
 * completes or undoes that one migration by hand.
 */
class ProvisionTenant implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Longer than any real run. Only matters when the process is killed before
     * it can release the lock: a retry is refused until this has passed.
     */
    private const LOCK_SECONDS = 1800;

    /** @var TenantWithDatabase */
    protected $tenant;

    public function __construct(TenantWithDatabase $tenant)
    {
        $this->tenant = $tenant;
    }

    public static function isRunningFor(Tenant $tenant): bool
    {
        return Cache::lock(self::lockName($tenant->id))->isLocked();
    }

    public static function lockName(string $tenantId): string
    {
        return "tenant-provisioning:{$tenantId}";
    }

    public function handle(): void
    {
        $lock = Cache::lock(self::lockName($this->tenant->getTenantKey()), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new RuntimeException('Provisioning is already running for this tenant.');
        }

        try {
            $this->provision();
        } catch (Throwable $e) {
            // A step that throws leaves tenancy initialized, and the failure
            // would then be logged to the tenant database, not the central one.
            tenancy()->end();

            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function provision(): void
    {
        // The queued copy may be old: another run can have finished since.
        $tenant = Tenant::findOrFail($this->tenant->getTenantKey());

        if (! $tenant->needsProvisioning()) {
            return;
        }

        // Cleared by CreateTenantFirstAdmin. Tells a half-built database apart
        // from a working one when the status alone cannot (an active or
        // suspended tenant whose missing database is being rebuilt).
        $tenant->provisioning_incomplete = true;
        $tenant->save();

        if (! $tenant->databaseExists()) {
            app()->call([new CreateDatabase($tenant), 'handle']);
        }

        (new MigrateDatabase($tenant))->handle();

        // Not stancl's SeedDatabase: it does not pass --force, without which the
        // command asks for confirmation in production and seeds nothing.
        Artisan::call('tenants:seed', [
            '--tenants' => [$tenant->getTenantKey()],
            '--force' => true,
        ]);

        (new CreateTenantFirstAdmin($tenant))->handle();
    }
}
