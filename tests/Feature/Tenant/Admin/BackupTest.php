<?php

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * Tenancy has no automatic "end of request" hook outside of a real PHP-FPM
 * style process boundary, so within a single test process the tenant
 * connection stays the default connection after an HTTP call. Revert to the
 * central connection after every test so RefreshDatabase's teardown rolls
 * back the connection it actually started a transaction on.
 */
afterEach(function () {
    tenancy()->end();
});

function provisionBackupTestTenant(string $domain): Tenant
{
    $tenant = Tenant::create(['company_name' => 'Acme Co']);
    $tenant->domains()->create(['domain' => $domain]);

    return $tenant;
}

/**
 * Backups are owner-only (backups.manage), so the actor is the tenant owner:
 * a role-less factory user.
 */
function loginAsBackupOwner(string $domain): User
{
    tenancy()->initialize(Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $domain))->firstOrFail());

    $owner = User::factory()->create([
        'email' => 'boss@example.com',
        'password' => 'password',
    ]);

    tenancy()->end();

    test()->post("http://{$domain}/login", [
        'email' => 'boss@example.com',
        'password' => 'password',
    ]);

    return $owner;
}

test('the owner can create a backup, which writes a row and a real file on the private local disk', function () {
    $domain = 'backup-create.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    loginAsBackupOwner($domain);

    $response = test()->post("http://{$domain}/backups");

    $response->assertRedirect();

    $tenant->run(function () {
        $backup = Backup::query()->latest()->first();

        expect($backup)->not->toBeNull()
            ->and($backup->status)->toBe('completed')
            ->and($backup->disk)->toBe('local')
            ->and($backup->size_bytes)->toBeGreaterThan(0)
            ->and($backup->created_by)->not->toBeNull();

        $path = 'backups/'.tenant('id').'/'.$backup->filename;

        expect(Storage::disk('local')->exists($path))->toBeTrue();
    });

    $tenant->delete();
});

/**
 * Regression test for the exact bug legacy (day_khata's
 * databasebackupcontroller.php) had: backup files were written under
 * public_path('backup/'), which the webserver serves directly with zero
 * auth. This app's backups must never resolve to a path under public_path().
 */
test('a backup file is never stored under the public webroot', function () {
    $domain = 'backup-not-public.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    loginAsBackupOwner($domain);

    test()->post("http://{$domain}/backups");

    $tenant->run(function () {
        $backup = Backup::query()->latest()->firstOrFail();
        $path = 'backups/'.tenant('id').'/'.$backup->filename;
        $absolutePath = Storage::disk('local')->path($path);

        expect(Storage::disk('local')->exists($path))->toBeTrue()
            ->and(str_starts_with($absolutePath, public_path()))->toBeFalse();
    });

    $tenant->delete();
});

test('downloading a backup streams the actual file content', function () {
    $domain = 'backup-download.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    loginAsBackupOwner($domain);

    test()->post("http://{$domain}/backups");

    $backupId = null;
    $expectedSize = null;
    $tenant->run(function () use (&$backupId, &$expectedSize) {
        $backup = Backup::query()->latest()->firstOrFail();
        $backupId = $backup->id;
        $expectedSize = $backup->size_bytes;
    });

    $response = test()->get("http://{$domain}/backups/{$backupId}/download");

    $response->assertOk();
    expect(strlen($response->streamedContent()))->toBe($expectedSize);

    $tenant->delete();
});

/**
 * Completed backups younger than the retention floor cannot be deleted, so
 * this one is aged past the configured window first.
 */
test('destroying a backup past the retention window removes both the database row and the underlying file', function () {
    config(['backup.retention_days' => 400]);
    $domain = 'backup-destroy.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    $owner = loginAsBackupOwner($domain);

    test()->post("http://{$domain}/backups");

    $backupId = null;
    $path = null;
    $filename = null;
    $tenant->run(function () use (&$backupId, &$path, &$filename) {
        $backup = Backup::query()->latest()->firstOrFail();
        $backupId = $backup->id;
        $filename = $backup->filename;
        $path = 'backups/'.tenant('id').'/'.$backup->filename;
        Backup::query()->whereKey($backup->id)->update(['created_at' => now()->subDays(401)]);
    });

    $response = test()->delete("http://{$domain}/backups/{$backupId}");
    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Backup deleted.');

    $tenant->run(function () use ($backupId, $path, $filename, $owner) {
        expect(Backup::find($backupId))->toBeNull()
            ->and(Storage::disk('local')->exists($path))->toBeFalse();

        $audit = ActivityLog::query()->where('action', 'backup.deleted')->sole();

        expect((int) $audit->subject_id)->toBe((int) $backupId)
            ->and((int) $audit->user_id)->toBe((int) $owner->id)
            ->and($audit->description)->toContain($filename)
            ->and($audit->description)->toContain(now()->subDays(401)->toDateString())
            ->and($audit->old_values['filename'])->toBe($filename)
            ->and($audit->old_values['status'])->toBe('completed')
            ->and($audit->old_values['created_at'])->not->toBeNull();
    });

    $tenant->delete();
});

test('a completed backup inside the retention window cannot be deleted', function () {
    // Below the 365-day floor: the floor wins.
    config(['backup.retention_days' => 30]);
    $domain = 'backup-destroy-retained.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    loginAsBackupOwner($domain);

    test()->post("http://{$domain}/backups");

    $backupId = null;
    $path = null;
    $tenant->run(function () use (&$backupId, &$path) {
        $backup = Backup::query()->latest()->firstOrFail();
        $backupId = $backup->id;
        $path = 'backups/'.tenant('id').'/'.$backup->filename;
        Backup::query()->whereKey($backup->id)->update(['created_at' => now()->subDays(100)]);
    });

    test()->delete("http://{$domain}/backups/{$backupId}")
        ->assertRedirect()
        ->assertSessionHasErrors('backup')
        ->assertSessionMissing('status');

    $tenant->run(function () use ($backupId, $path) {
        expect(Backup::find($backupId))->not->toBeNull()
            ->and(Storage::disk('local')->exists($path))->toBeTrue()
            ->and(ActivityLog::query()->where('action', 'backup.deleted')->count())->toBe(0);
    });

    $tenant->delete();
});

test('a failed backup can be deleted at any time and the delete is audited', function () {
    $domain = 'backup-destroy-failed.tenant-test';
    $tenant = provisionBackupTestTenant($domain);
    $owner = loginAsBackupOwner($domain);

    $backupId = $tenant->run(fn (): int => (int) Backup::create([
        'filename' => 'backup_2026_01_01_000000_abcdef.sqlite',
        'disk' => 'local',
        'size_bytes' => null,
        'status' => 'failed',
        'created_by' => $owner->id,
    ])->id);

    test()->delete("http://{$domain}/backups/{$backupId}")
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Backup deleted.');

    $tenant->run(function () use ($backupId) {
        $audit = ActivityLog::query()->where('action', 'backup.deleted')->sole();

        expect(Backup::find($backupId))->toBeNull()
            ->and((int) $audit->subject_id)->toBe($backupId)
            ->and($audit->old_values['status'])->toBe('failed')
            ->and($audit->description)->toContain('backup_2026_01_01_000000_abcdef.sqlite');
    });

    $tenant->delete();
});

test('a non-admin cannot access any backup route', function () {
    $domain = 'backup-staff.tenant-test';
    $tenant = provisionBackupTestTenant($domain);

    $tenant->run(function () {
        $staffRole = Role::query()->where('slug', 'cashier')->firstOrFail();
        User::factory()->create([
            'email' => 'staffer@example.com',
            'password' => 'password',
            'role_id' => $staffRole->id,
        ]);
    });

    test()->post("http://{$domain}/login", [
        'email' => 'staffer@example.com',
        'password' => 'password',
    ]);

    test()->get("http://{$domain}/backups")->assertForbidden();
    test()->post("http://{$domain}/backups")->assertForbidden();
    test()->get("http://{$domain}/backups/1/download")->assertForbidden();
    test()->delete("http://{$domain}/backups/1")->assertForbidden();

    $tenant->delete();
});

test('a non-owner admin role user gets 403 on every backup route', function () {
    $domain = 'backup-admin-role.tenant-test';
    $tenant = provisionBackupTestTenant($domain);

    $tenant->run(function () {
        $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();
        User::factory()->create([
            'email' => 'adminrole@example.com',
            'password' => 'password',
            'role_id' => $adminRole->id,
        ]);
    });

    test()->post("http://{$domain}/login", [
        'email' => 'adminrole@example.com',
        'password' => 'password',
    ]);

    test()->get("http://{$domain}/backups")->assertForbidden();
    test()->post("http://{$domain}/backups")->assertForbidden();
    test()->get("http://{$domain}/backups/1/download")->assertForbidden();
    test()->delete("http://{$domain}/backups/1")->assertForbidden();

    $tenant->delete();
});
