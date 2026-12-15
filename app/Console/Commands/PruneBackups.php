<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes tenant backups (file + Backup row) older than the retention window.
 * IRD requires business records to be kept, so the window defaults to ~7
 * years (config backup.retention_days / BACKUP_RETENTION_DAYS) and is never
 * allowed below 365 days. The newest completed backups are always kept.
 */
class PruneBackups extends Command
{
    public const MINIMUM_RETENTION_DAYS = 365;

    public const KEEP_LATEST = 3;

    /**
     * @var string
     */
    protected $signature = 'backups:prune {--dry-run : List what would be deleted without deleting}';

    /**
     * @var string
     */
    protected $description = 'Delete tenant backups older than the retention window (never the latest 3)';

    public function handle(): int
    {
        $days = max(self::MINIMUM_RETENTION_DAYS, (int) config('backup.retention_days', 2555));
        $cutoff = now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');
        $failed = false;

        Tenant::query()->each(function (Tenant $tenant) use ($cutoff, $dryRun, &$failed): void {
            try {
                $count = $tenant->run(fn () => $this->pruneCurrentTenant($cutoff, $dryRun));
                $verb = $dryRun ? 'would prune' : 'pruned';
                $this->info("Tenant {$tenant->getTenantKey()}: {$verb} {$count} backup(s).");
            } catch (Throwable $e) {
                tenancy()->end();
                report($e);
                $failed = true;
                $this->error("Tenant {$tenant->getTenantKey()}: prune failed - {$e->getMessage()}");
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Runs inside the tenant's context; returns the number of pruned rows.
     */
    private function pruneCurrentTenant(Carbon $cutoff, bool $dryRun): int
    {
        $protectedIds = Backup::query()
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::KEEP_LATEST)
            ->pluck('id');

        $expired = Backup::query()
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('id', $protectedIds)
            ->get();

        foreach ($expired as $backup) {
            if ($dryRun) {
                continue;
            }

            $path = 'backups/'.tenant('id').'/'.$backup->filename;
            $disk = Storage::disk($backup->disk);

            if ($disk->exists($path)) {
                $disk->delete($path);
            }

            ActivityLog::record('backup.pruned', $backup, "Backup {$backup->filename} pruned by retention policy.");
            $backup->delete();
        }

        return $expired->count();
    }
}
