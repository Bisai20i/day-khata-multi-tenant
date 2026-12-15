<?php

use App\Models\Backup;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TenantBackupsFailed;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
    Carbon::setTestNow();
});

function makeAgedBackup(Tenant $tenant, string $name, int $daysOld, string $status = 'completed'): Backup
{
    Storage::disk('local')->put("backups/{$tenant->id}/{$name}", 'x');
    $owner = User::query()->where('is_owner', true)->first() ?? User::factory()->create();

    $backup = Backup::create([
        'filename' => $name, 'disk' => 'local', 'size_bytes' => 1, 'status' => $status, 'created_by' => $owner->id,
    ]);
    $backup->forceFill(['created_at' => now()->subDays($daysOld)])->save();

    return $backup;
}

it('prunes only backups older than the window and always keeps the latest 3', function () {
    Storage::fake('local');
    config(['backup.retention_days' => 400]);
    $tenant = Tenant::create(['company_name' => 'Acme Co']);

    $tenant->run(function () use ($tenant) {
        makeAgedBackup($tenant, 'old1.sql', 900);
        makeAgedBackup($tenant, 'old2.sql', 800);
        makeAgedBackup($tenant, 'old3.sql', 700);
        makeAgedBackup($tenant, 'old4.sql', 600);
        makeAgedBackup($tenant, 'recent.sql', 10);
    });

    $this->artisan('backups:prune')->assertSuccessful();

    $tenant->run(function () use ($tenant) {
        // recent + the two newest old ones are protected (latest 3 completed).
        expect(Backup::query()->pluck('filename')->sort()->values()->all())
            ->toBe(['old3.sql', 'old4.sql', 'recent.sql']);
        Storage::disk('local')->assertMissing("backups/{$tenant->id}/old1.sql");
        Storage::disk('local')->assertExists("backups/{$tenant->id}/old4.sql");
    });
});

it('never lets the retention window drop below 365 days', function () {
    Storage::fake('local');
    config(['backup.retention_days' => 1]);
    $tenant = Tenant::create(['company_name' => 'Acme Co']);

    $tenant->run(function () use ($tenant) {
        foreach (['a', 'b', 'c'] as $n) {
            makeAgedBackup($tenant, "keep-{$n}.sql", 5);
        }
        makeAgedBackup($tenant, 'thirty.sql', 30);
    });

    $this->artisan('backups:prune')->assertSuccessful();

    $tenant->run(fn () => expect(Backup::query()->where('filename', 'thirty.sql')->exists())->toBeTrue());
});

it('deletes nothing on --dry-run', function () {
    Storage::fake('local');
    config(['backup.retention_days' => 400]);
    $tenant = Tenant::create(['company_name' => 'Acme Co']);

    $tenant->run(function () use ($tenant) {
        foreach (range(1, 5) as $i) {
            makeAgedBackup($tenant, "old{$i}.sql", 900 + $i);
        }
    });

    $this->artisan('backups:prune --dry-run')->assertSuccessful();

    $tenant->run(function () use ($tenant) {
        expect(Backup::query()->count())->toBe(5);
        Storage::disk('local')->assertExists("backups/{$tenant->id}/old5.sql");
    });
});

it('alerts platform admins and exits non-zero when a tenant backup fails', function () {
    Notification::fake();
    PlatformAdmin::factory()->create(['email' => 'ops@example.com', 'is_active' => true]);
    // Active tenant with no owner/admin user: backupTenant() throws.
    Tenant::create(['company_name' => 'Broken Co']);

    $this->artisan('backups:run-daily')->assertFailed();

    Notification::assertSentOnDemand(TenantBackupsFailed::class, function ($notification, $channels, $notifiable) {
        return in_array('ops@example.com', (array) $notifiable->routes['mail'], true)
            && count($notification->failures) === 1;
    });
});
