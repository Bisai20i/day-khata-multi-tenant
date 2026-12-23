<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\TenantStatus;
use App\Mail\TenantWelcomeMail;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Models\User;
use App\Support\PlatformMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Throwable;

/**
 * Last step of App\Jobs\ProvisionTenant, run once the database is migrated and seeded.
 * Creates the tenant's first admin user from the payload TenantController::store() stashed
 * on the tenant's virtual `data` column (see App\Models\Tenant / getCustomColumns()), then
 * flips a Provisioning tenant to Active. Any other status is kept: re-provisioning a
 * suspended tenant must not lift its suspension. Safe to run again: an admin user created
 * by an earlier run is left as it is.
 *
 * pending_admin is only ever set by TenantController::store(). Tenants created any other way
 * (Tenant::create() directly, e.g. throughout the test suite and in tinker) still run this
 * same pipeline once TenantCreated fires, so admin creation is skipped rather than assumed
 * when there's no payload to act on - the status is still updated either way.
 */
class CreateTenantFirstAdmin implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var TenantWithDatabase */
    protected $tenant;

    public function __construct(TenantWithDatabase $tenant)
    {
        $this->tenant = $tenant;
    }

    public function handle(): void
    {
        // Re-fetch rather than trust the (de)serialized instance passed down
        // the job pipeline - this also guarantees `data` (and therefore
        // pending_admin) is freshly decoded from the DB rather than relying
        // on whatever decode state the instance happened to carry through
        // serialization.
        $tenant = $this->tenant->fresh();

        $pendingAdmin = $tenant->pending_admin;

        if ($pendingAdmin !== null) {
            $tenant->run(function () use ($pendingAdmin): void {
                if (User::where('email', $pendingAdmin['email'])->doesntExist()) {
                    $role = Role::where('slug', 'admin')->firstOrFail();

                    // is_owner is deliberately not fillable, so the first admin is
                    // made the owner by explicit assignment. The admin role is kept
                    // alongside it during the transition to owner-based control.
                    $user = new User([
                        'name' => $pendingAdmin['name'],
                        'email' => $pendingAdmin['email'],
                        // Already hashed by TenantController::store() before being stashed;
                        // the `hashed` cast on User::password only re-hashes when a value
                        // isn't already a recognized hash (Hash::isHashed()), so this is safe.
                        'password' => $pendingAdmin['password'],
                        'role_id' => $role->id,
                    ]);
                    $user->forceFill(['is_owner' => true])->save();
                }

                // Off is the column default, so only an explicit opt-in writes.
                if ($pendingAdmin['nepali_sales_bill_enabled'] ?? false) {
                    CompanySetting::current()->update(['nepali_sales_bill_enabled' => true]);
                }
            });

            $this->sendWelcomeMail($tenant, $pendingAdmin);
        }

        // Read again: the status may have changed while the above was running.
        $tenant = $tenant->fresh();

        if ($tenant->status === TenantStatus::Provisioning) {
            $tenant->status = TenantStatus::Active;
        }

        $tenant->pending_admin = null;
        $tenant->provisioning_incomplete = null;
        $tenant->save();
    }

    /**
     * Best-effort: a mail failure never blocks provisioning itself, since
     * the admin user has already been created successfully by this point.
     *
     * @param  array{name: string, email: string, password: string, domain: string, nepali_sales_bill_enabled?: bool}  $pendingAdmin
     */
    private function sendWelcomeMail(TenantWithDatabase $tenant, array $pendingAdmin): void
    {
        $appUrl = (string) config('app.url');
        $scheme = parse_url($appUrl, PHP_URL_SCHEME) ?: 'http';
        $port = parse_url($appUrl, PHP_URL_PORT);
        $portSuffix = $port !== null ? ":{$port}" : '';

        try {
            PlatformMailer::apply();

            Mail::to($pendingAdmin['email'])->send(new TenantWelcomeMail(
                companyName: $tenant->company_name,
                adminName: $pendingAdmin['name'],
                loginUrl: "{$scheme}://{$pendingAdmin['domain']}{$portSuffix}/login",
            ));
        } catch (Throwable) {
            // Intentionally swallowed - see comment above.
        }
    }
}
