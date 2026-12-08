<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Http\Controllers\Tenant\Admin\BackupController;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Takes the daily automatic database backup for every active tenant, via the
 * exact same BackupController::performBackup() path the owner's manual
 * "Create backup" button uses (same dump, same private-disk location, same
 * Backup row, failed attempts recorded as "failed" rows). Scheduled for the
 * evening in routes/console.php.
 *
 * backups.created_by is NOT NULL, so each backup is attributed to the
 * tenant owner (the only user backups.manage allows), falling back to an
 * admin-role user the way fiscal-year:auto-start picks its actor. One
 * tenant's failure is reported and the loop continues; the command exits
 * non-zero if any tenant failed. Suspended/provisioning tenants are skipped.
 */
class RunDailyBackups extends Command
{
    /**
     * @var string
     */
    protected $signature = 'backups:run-daily';

    /**
     * @var string
     */
    protected $description = 'Create the daily automatic database backup for every active tenant';

    public function handle(): int
    {
        $failures = 0;

        Tenant::query()
            ->where('status', TenantStatus::Active)
            ->each(function (Tenant $tenant) use (&$failures): void {
                try {
                    $filename = $tenant->run(fn () => $this->backupTenant());
                    $this->info("Tenant {$tenant->getTenantKey()}: backup {$filename} created.");
                } catch (Throwable $e) {
                    // run() does not end tenancy when its callback throws.
                    tenancy()->end();
                    report($e);
                    $failures++;
                    $this->error("Tenant {$tenant->getTenantKey()}: automatic backup failed - {$e->getMessage()}");
                }
            });

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Runs inside the tenant's context; returns the new backup's filename.
     */
    private function backupTenant(): string
    {
        $actor = User::query()->where('is_owner', true)->first()
            ?? User::query()->whereHas('role', fn ($query) => $query->where('slug', 'admin'))->first();

        if ($actor === null) {
            throw new RuntimeException('no owner or admin user to attribute the backup to.');
        }

        $backup = (new BackupController)->performBackup($actor);

        if ($backup->status !== 'completed') {
            throw new RuntimeException("the backup attempt was recorded as \"{$backup->status}\" ({$backup->filename}).");
        }

        return $backup->filename;
    }
}
