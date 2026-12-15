<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Restores a tenant's MySQL/MariaDB backup (a mysqldump .sql file taken by
 * BackupController::performBackup) with the mysql CLI.
 *
 * Safe by default: with no --into the dump is loaded into a NEW scratch
 * database named <tenantdb>_restore_<timestamp>, so the command doubles as the
 * restore drill IRD's backup rules require. The live tenant database is only
 * ever written when --into names it explicitly AND --force is given AND the
 * operator confirms interactively (--no-interaction with --force skips the
 * prompt). The password is passed through MYSQL_PWD, never on the command
 * line, exactly like the dump.
 *
 * --force never widens the set of writable targets: the central database,
 * MySQL system schemas, and any other tenant's database are refused outright
 * (see forbiddenTargetReason()).
 */
class RestoreBackup extends Command
{
    /**
     * @var string
     */
    protected $signature = 'backups:restore
        {tenant : Tenant id}
        {--backup=latest : Backup id, or "latest" for the newest completed backup}
        {--into= : Target database name (default: a new <tenantdb>_restore_<timestamp> scratch database)}
        {--force : Required to restore over the live tenant database or into an existing database}';

    /**
     * @var string
     */
    protected $description = 'Restore a tenant backup into a scratch database (or, with --force, the live one)';

    private const DATABASE_NAME_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]{0,63}$/';

    private const MAX_DATABASE_NAME_LENGTH = 64;

    private const SCRATCH_INFIX = '_restore_';

    /**
     * Schemas MySQL/MariaDB own; never a restore target, --force or not.
     */
    private const SYSTEM_SCHEMAS = ['mysql', 'sys', 'information_schema', 'performance_schema'];

    public function handle(): int
    {
        $tenant = Tenant::query()->find($this->argument('tenant'));

        if ($tenant === null) {
            $this->error("Unknown tenant \"{$this->argument('tenant')}\".");

            return self::FAILURE;
        }

        $liveDatabase = (string) $tenant->database()->getName();
        $connection = $this->tenantConnection($tenant);
        $driver = $connection['driver'] ?? null;

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->error('backups:restore only supports MySQL/MariaDB tenant databases.');

            return self::FAILURE;
        }

        $explicitTarget = (string) $this->option('into');
        $target = $explicitTarget !== '' ? $explicitTarget : $this->scratchDatabaseName($liveDatabase);

        if (! preg_match(self::DATABASE_NAME_PATTERN, $target)) {
            $this->error($explicitTarget !== ''
                ? "Invalid --into database name \"{$target}\": use 1-64 letters, digits, underscores or hyphens, starting with a letter, digit or underscore."
                : "Could not derive a valid scratch database name from \"{$liveDatabase}\"; pass a valid --into name.");

            return self::FAILURE;
        }

        // MySQL on Windows/macOS compares schema names case-insensitively, so
        // "TENANTx" must count as the live database, not slip past as a new one.
        if (strcasecmp($target, $liveDatabase) === 0) {
            $target = $liveDatabase;
        }

        $isLive = $target === $liveDatabase;

        if (! $isLive && ($refusal = $this->forbiddenTargetReason($tenant, $target)) !== null) {
            $this->error("Refusing to restore into \"{$target}\": {$refusal}");

            return self::FAILURE;
        }

        if ($isLive && ! $this->option('force')) {
            $this->error('Refusing to restore over the live tenant database without --force.');

            return self::FAILURE;
        }

        $backup = $this->resolveBackup($tenant, (string) $this->option('backup'));

        if ($backup === null) {
            $this->error('No matching completed backup was found for this tenant.');

            return self::FAILURE;
        }

        // Captured as plain values now: after a live restore the Backup row
        // this model came from may no longer exist (the dump predates it).
        $filename = (string) $backup->filename;
        $path = 'backups/'.$tenant->getTenantKey().'/'.$filename;
        $disk = Storage::disk($backup->disk);

        if (! $disk->exists($path)) {
            $this->error("Backup file {$filename} is missing from storage.");

            return self::FAILURE;
        }

        $expected = $backup->getAttribute('checksum');

        if (is_string($expected) && $expected !== '' && ! hash_equals(strtolower($expected), $this->checksum($disk->readStream($path)))) {
            $this->error('Backup checksum mismatch - the file is corrupt or was modified. Aborting.');

            return self::FAILURE;
        }

        if ($isLive && $this->input->isInteractive()
            && ! $this->confirm("This will OVERWRITE the live database \"{$liveDatabase}\" with backup {$filename}. Continue?", false)) {
            $this->warn('Restore cancelled.');

            return self::FAILURE;
        }

        try {
            $this->prepareTarget($connection, $target, $isLive);
            $this->load($connection, $target, $disk->readStream($path));
        } catch (Throwable $e) {
            report($e);
            PlatformAdminActivityLog::record('backup.restore_failed', $tenant, [
                'backup' => $filename, 'target' => $target, 'error' => $e->getMessage(),
            ]);
            $this->error("Restore failed - {$e->getMessage()}");

            return self::FAILURE;
        }

        $tenantLogged = $isLive && $this->recordLiveRestoreInTenant($tenant, $filename);

        if ($isLive && ! $tenantLogged) {
            $this->warn("No tenant activity entry was written (backup {$filename} is not in the restored data); the central platform log records this restore.");
        }

        PlatformAdminActivityLog::record('backup.restored', $tenant, [
            'backup' => $filename, 'target' => $target, 'live' => $isLive, 'tenant_activity_logged' => $tenantLogged,
        ]);

        $this->info("Backup {$filename} restored into database \"{$target}\".");

        return self::SUCCESS;
    }

    /**
     * The tenant's MySQL connection definition (driver, host, port, user,
     * password). A seam so tests can substitute a fake MySQL definition while
     * the tenant itself keeps running on its real (SQLite) test database.
     *
     * @return array<string, mixed>
     */
    protected function tenantConnection(Tenant $tenant): array
    {
        return $tenant->database()->connection();
    }

    /**
     * Looks the backup up inside the tenant's own database. A seam for tests;
     * production always reads the tenant's backups table.
     */
    protected function resolveBackup(Tenant $tenant, string $selector): ?Backup
    {
        /** @var Backup|null $backup */
        $backup = $tenant->run(fn () => $this->findBackup($selector));

        return $backup;
    }

    /**
     * <tenantdb>_restore_<YmdHis>, with the tenant part truncated so the
     * whole name fits MySQL's 64-character identifier limit. Production
     * tenant names are "tenant" + a hyphenated UUID (42 chars), which plus the
     * 23-char suffix would be 65 - one too many.
     */
    private function scratchDatabaseName(string $liveDatabase): string
    {
        $suffix = self::SCRATCH_INFIX.now()->format('YmdHis');

        return substr($liveDatabase, 0, self::MAX_DATABASE_NAME_LENGTH - strlen($suffix)).$suffix;
    }

    /**
     * Why a non-live target must not be written, or null when it is safe.
     * --force only means "overwrite an existing scratch database"; it must
     * never let a typo point the restore at the central database, a MySQL
     * system schema, or another tenant's live database. Comparisons are
     * case-insensitive because MySQL's can be.
     */
    private function forbiddenTargetReason(Tenant $tenant, string $target): ?string
    {
        $lower = strtolower($target);

        if (in_array($lower, self::SYSTEM_SCHEMAS, true)) {
            return 'it is a MySQL system schema.';
        }

        $centralConnection = (string) config('tenancy.database.central_connection');
        $centralDatabases = array_filter([
            config('database.connections.mysql.database'),
            config("database.connections.{$centralConnection}.database"),
        ], 'is_string');

        foreach ($centralDatabases as $central) {
            if (strcasecmp($central, $target) === 0) {
                return 'it is the central application database.';
            }
        }

        $prefix = strtolower((string) config('tenancy.database.prefix'));

        if ($prefix !== '' && str_starts_with($lower, $prefix) && ! str_contains($lower, self::SCRATCH_INFIX)) {
            return "names starting with \"{$prefix}\" are tenant databases; only this tenant's own database or a \"".self::SCRATCH_INFIX.'" scratch name may be used.';
        }

        // Tenants can carry a custom db_name that ignores the prefix.
        foreach (Tenant::query()->whereKeyNot($tenant->getTenantKey())->cursor() as $other) {
            if (strcasecmp((string) $other->database()->getName(), $target) === 0) {
                return 'it is another tenant\'s live database.';
            }
        }

        return null;
    }

    /**
     * Records the live restore in the tenant's own activity log. The Backup
     * row the restore started from may not exist in the restored database
     * (the dump was taken before or while it was written), so the subject is
     * re-found by filename; with no row there is no honest subject, and the
     * central PlatformAdminActivityLog entry stands as the record instead of
     * an activity row pointing at a non-existent id. A failure here (e.g. an
     * older dump whose activity_logs schema lags the code) must not turn a
     * completed restore into a reported failure.
     */
    private function recordLiveRestoreInTenant(Tenant $tenant, string $filename): bool
    {
        try {
            return (bool) $tenant->run(function () use ($filename): bool {
                $subject = Backup::query()->where('filename', $filename)->orderByDesc('id')->first();

                if ($subject === null) {
                    return false;
                }

                ActivityLog::record('backup.restored', $subject, "Backup {$filename} restored over the live database.");

                return true;
            });
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function findBackup(string $selector): ?Backup
    {
        $query = Backup::query()->where('status', 'completed');

        if ($selector === '' || $selector === 'latest') {
            return $query->orderByDesc('created_at')->orderByDesc('id')->first();
        }

        return $query->whereKey($selector)->first();
    }

    /**
     * @param  resource|null  $stream
     */
    private function checksum($stream): string
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not read the backup file.');
        }

        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    /**
     * Creates the scratch database; refuses to reuse an existing non-live
     * database unless --force was given. The live database already exists.
     *
     * @param  array<string, mixed>  $connection
     */
    private function prepareTarget(array $connection, string $target, bool $isLive): void
    {
        if ($isLive) {
            return;
        }

        $exists = $this->mysql($connection, null, [
            '-N', '-e', "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '{$target}'",
        ]);

        if (trim($exists->output()) !== '0' && ! $this->option('force')) {
            throw new RuntimeException("Database \"{$target}\" already exists; pass --force to restore into it.");
        }

        $this->mysql($connection, null, ['-e', "CREATE DATABASE IF NOT EXISTS `{$target}`"]);
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  resource|null  $stream
     */
    private function load(array $connection, string $target, $stream): void
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not read the backup file.');
        }

        try {
            $this->mysql($connection, $target, [], $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  list<string>  $arguments
     * @param  resource|null  $input
     */
    private function mysql(array $connection, ?string $database, array $arguments, $input = null): ProcessResult
    {
        $command = [
            (string) (config('backup.mysql_path') ?: 'mysql'),
            '--host='.($connection['host'] ?? '127.0.0.1'),
            '--port='.($connection['port'] ?? '3306'),
            '--user='.($connection['username'] ?? ''),
            ...$arguments,
        ];

        // --database= rather than a positional argument, so a name can never
        // be parsed by the client as an option.
        if ($database !== null) {
            $command[] = '--database='.$database;
        }

        $pending = Process::env(['MYSQL_PWD' => $connection['password'] ?? ''])->timeout(3600);

        if ($input !== null) {
            $pending = $pending->input($input);
        }

        $result = $pending->run($command);

        if ($result->failed()) {
            throw new RuntimeException('mysql failed: '.trim($result->errorOutput()));
        }

        return $result;
    }
}
