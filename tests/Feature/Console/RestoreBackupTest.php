<?php

use App\Console\Commands\RestoreBackup;
use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * The real command, with only the tenant's connection definition swapped for
 * a fake MySQL one so the driver guard passes. Everything else - tenant
 * lookup, the backup lookup inside the tenant's (SQLite test) database, the
 * target-name guards, the post-restore activity log - runs for real. The
 * mysql client itself is Process::fake'd and stray processes are prevented,
 * so no MySQL server is ever contacted.
 */
class RestoreBackupWithFakeMysqlConnection extends RestoreBackup
{
    protected function tenantConnection(Tenant $tenant): array
    {
        return [
            'driver' => 'mysql', 'host' => 'db.test', 'port' => '3306', 'username' => 'u', 'password' => 'secret',
            'database' => $tenant->database()->getName(),
        ];
    }
}

beforeEach(function () {
    Process::preventStrayProcesses();
    config(['backup.mysql_path' => 'mysql-test-bin']);
});

afterEach(function () {
    tenancy()->end();
});

/**
 * Re-registers backups:restore as the fake-MySQL subclass. The console
 * application is already built (RefreshDatabase ran migrate through it), so a
 * container binding alone would not reach it; adding the command replaces the
 * one registered under the same name.
 */
function useFakeMysqlRestoreCommand(): void
{
    app(Kernel::class)->registerCommand(app(RestoreBackupWithFakeMysqlConnection::class));
}

/**
 * A tenant on the normal test (SQLite) database, optionally holding one
 * completed Backup row and its file, with the fake-MySQL command registered.
 */
function restoreTenantWithBackup(?string $filename = 'dump.sql', bool $writeFile = true): Tenant
{
    Storage::fake('local');
    $tenant = Tenant::create(['company_name' => 'Acme Co']);

    $tenant->run(function () use ($tenant, $filename, $writeFile) {
        $owner = User::query()->where('is_owner', true)->first() ?? User::factory()->create();

        if ($filename !== null) {
            if ($writeFile) {
                Storage::disk('local')->put("backups/{$tenant->id}/{$filename}", 'SELECT 1;');
            }

            Backup::create([
                'filename' => $filename, 'disk' => 'local', 'size_bytes' => 9, 'status' => 'completed', 'created_by' => $owner->id,
            ]);
        }
    });

    useFakeMysqlRestoreCommand();

    return $tenant;
}

function restoreCommandLine(PendingProcess $process): string
{
    return implode(' ', (array) $process->command);
}

it('refuses an unknown tenant', function () {
    Process::fake();

    $this->artisan('backups:restore', ['tenant' => 'nope'])
        ->expectsOutputToContain('Unknown tenant')
        ->assertFailed();

    Process::assertNothingRan();
});

it('refuses a tenant whose database is not MySQL/MariaDB', function () {
    Process::fake();
    Storage::fake('local');
    $tenant = Tenant::create(['company_name' => 'Acme Co']);

    // The unmodified command: the test tenant really is on SQLite.
    $this->artisan('backups:restore', ['tenant' => $tenant->id])
        ->expectsOutputToContain('only supports MySQL/MariaDB')
        ->assertFailed();

    Process::assertNothingRan();
});

it('refuses when the backup file is missing from storage', function () {
    Process::fake();
    $tenant = restoreTenantWithBackup('gone.sql', writeFile: false);

    $this->artisan('backups:restore', ['tenant' => $tenant->id])
        ->expectsOutputToContain('gone.sql is missing from storage')
        ->assertFailed();

    Process::assertNothingRan();
});

it('refuses when the tenant has no completed backup', function () {
    Process::fake();
    $tenant = restoreTenantWithBackup(null);

    $this->artisan('backups:restore', ['tenant' => $tenant->id])
        ->expectsOutputToContain('No matching completed backup')
        ->assertFailed();

    Process::assertNothingRan();
});

it('refuses to restore over the live database without --force', function () {
    Process::fake();
    $tenant = restoreTenantWithBackup();
    $live = $tenant->database()->getName();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $live])
        ->expectsOutputToContain('without --force')
        ->assertFailed();

    Process::assertNothingRan();
});

it('treats a different-case spelling of the live database as the live database', function () {
    Process::fake();
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => strtoupper($tenant->database()->getName())])
        ->expectsOutputToContain('without --force')
        ->assertFailed();

    Process::assertNothingRan();
});

it('rejects an invalid explicit --into name with a clear error', function (string $into) {
    Process::fake();
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $into, '--force' => true])
        ->expectsOutputToContain('Invalid --into database name')
        ->assertFailed();

    Process::assertNothingRan();
})->with([
    'sql injection' => ['x`; DROP DATABASE y'],
    'quote' => ["scratch'db"],
    'leading hyphen (client option)' => ['-e'],
    'dot' => ['other.db'],
    'longer than 64 chars' => [str_repeat('a', 65)],
]);

it('refuses the central database even with --force', function (string $into) {
    Process::fake();
    config(['database.connections.mysql.database' => 'daykhata_central']);
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $into, '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('central application database')
        ->assertFailed();

    Process::assertNothingRan();
})->with(['exact' => ['daykhata_central'], 'other case' => ['DayKhata_Central']]);

it('refuses MySQL system schemas even with --force', function (string $into) {
    Process::fake();
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $into, '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('MySQL system schema')
        ->assertFailed();

    Process::assertNothingRan();
})->with(['mysql', 'sys', 'information_schema', 'PERFORMANCE_SCHEMA']);

it('refuses another tenant\'s database even with --force', function () {
    Process::fake();
    $other = Tenant::create(['company_name' => 'Other Co']);
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $other->database()->getName(), '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('are tenant databases')
        ->assertFailed();

    Process::assertNothingRan();
});

it('refuses any tenant-prefixed name that is not a _restore_ scratch database', function () {
    Process::fake();
    $tenant = restoreTenantWithBackup();
    $prefix = (string) config('tenancy.database.prefix');

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $prefix.'_made_up', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('are tenant databases')
        ->assertFailed();

    Process::assertNothingRan();
});

it('allows a tenant-prefixed _restore_ scratch name with --force', function () {
    Process::fake(['*' => Process::result('1')]);
    $tenant = restoreTenantWithBackup();
    $target = config('tenancy.database.prefix').'_restore_drill';

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $target, '--force' => true])
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process) => str_contains(restoreCommandLine($process), "CREATE DATABASE IF NOT EXISTS `{$target}`"));
    Process::assertRan(fn (PendingProcess $process) => in_array('--database='.$target, (array) $process->command, true));
});

it('refuses to reuse an existing scratch database without --force', function () {
    Process::fake(['*' => Process::result('1')]);
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => 'drill_db'])
        ->expectsOutputToContain('already exists')
        ->assertFailed();

    Process::assertNotRan(fn (PendingProcess $process) => str_contains(restoreCommandLine($process), 'CREATE DATABASE'));
    expect(PlatformAdminActivityLog::query()->where('action', 'backup.restore_failed')->exists())->toBeTrue();
});

it('restores into a new scratch database by default, within 64 chars, with the password in env only', function () {
    Process::fake(['*' => Process::result('0')]);
    $tenant = restoreTenantWithBackup();
    $live = $tenant->database()->getName();
    $created = null;

    $this->artisan('backups:restore', ['tenant' => $tenant->id])->assertSuccessful();

    Process::assertRan(function (PendingProcess $process) use (&$created) {
        $command = restoreCommandLine($process);

        if (! preg_match('/CREATE DATABASE IF NOT EXISTS `([^`]+)`/', $command, $match)) {
            return false;
        }

        $created = $match[1];

        return str_starts_with($command, 'mysql-test-bin')
            && ! str_contains($command, 'secret')
            && ($process->environment['MYSQL_PWD'] ?? null) === 'secret';
    });

    // "tenant" + a hyphenated UUID is 42 chars; untruncated it would be 65.
    expect($created)->not->toBeNull()
        ->and(strlen($created))->toBeLessThanOrEqual(64)
        ->and($created)->toMatch('/_restore_\d{14}$/')
        ->and($created)->toStartWith(substr($live, 0, 41))
        ->and($created)->not->toBe($live);

    Process::assertRan(fn (PendingProcess $process) => in_array('--database='.$created, (array) $process->command, true)
        && ! str_contains(restoreCommandLine($process), 'CREATE DATABASE'));
    Process::assertNotRan(fn (PendingProcess $process) => in_array('--database='.$live, (array) $process->command, true));

    expect(PlatformAdminActivityLog::query()->where('action', 'backup.restored')->exists())->toBeTrue();
    expect($tenant->run(fn () => ActivityLog::query()->where('action', 'backup.restored')->exists()))->toBeFalse();
});

it('restores over the live database only with --force and --no-interaction, logging it in the tenant', function () {
    Process::fake(['*' => Process::result('0')]);
    $tenant = restoreTenantWithBackup();
    $live = $tenant->database()->getName();

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $live, '--force' => true, '--no-interaction' => true])
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process) => in_array('--database='.$live, (array) $process->command, true));
    Process::assertNotRan(fn (PendingProcess $process) => str_contains(restoreCommandLine($process), 'CREATE DATABASE'));

    $log = $tenant->run(fn () => ActivityLog::query()->where('action', 'backup.restored')->first());
    $backupId = $tenant->run(fn () => Backup::query()->where('filename', 'dump.sql')->value('id'));

    expect($log)->not->toBeNull()
        ->and($log->subject_type)->toBe((new Backup)->getMorphClass())
        ->and($log->subject_id)->toBe($backupId)
        ->and($log->description)->toContain('dump.sql');

    $central = PlatformAdminActivityLog::query()->where('action', 'backup.restored')->first();
    expect($central->metadata['live'])->toBeTrue()
        ->and($central->metadata['tenant_activity_logged'])->toBeTrue();
});

it('does not write a dangling tenant activity row when the restored data lacks the backup row', function () {
    $tenant = restoreTenantWithBackup();
    $live = $tenant->database()->getName();

    // Simulates loading a dump taken before the Backup row existed: the load
    // step wipes the row the command started from.
    Process::fake(function (PendingProcess $process) use ($tenant, $live) {
        if (in_array('--database='.$live, (array) $process->command, true)) {
            $tenant->run(fn () => Backup::query()->delete());
        }

        return Process::result('0');
    });

    $this->artisan('backups:restore', ['tenant' => $tenant->id, '--into' => $live, '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('No tenant activity entry was written')
        ->assertSuccessful();

    expect($tenant->run(fn () => ActivityLog::query()->where('action', 'backup.restored')->exists()))->toBeFalse();

    $central = PlatformAdminActivityLog::query()->where('action', 'backup.restored')->first();
    expect($central->metadata['backup'])->toBe('dump.sql')
        ->and($central->metadata['tenant_activity_logged'])->toBeFalse();
});

it('reports a failed mysql load and logs it', function () {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);
    $tenant = restoreTenantWithBackup();

    $this->artisan('backups:restore', ['tenant' => $tenant->id])
        ->expectsOutputToContain('Restore failed')
        ->assertFailed();

    expect(PlatformAdminActivityLog::query()->where('action', 'backup.restore_failed')->exists())->toBeTrue();
});
