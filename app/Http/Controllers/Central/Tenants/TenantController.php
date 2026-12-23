<?php

namespace App\Http\Controllers\Central\Tenants;

use App\Enums\SubscriptionState;
use App\Enums\TenantStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\UpdateTenantModulesRequest;
use App\Jobs\ProvisionTenant;
use App\Mail\TenantSuspensionMail;
use App\Models\PlatformAdminActivityLog;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\PermissionCatalog;
use App\Support\PlatformMailer;
use App\Support\Subscription\Subscription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Stancl\JobPipeline\JobPipeline;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Events\TenantCreated;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class TenantController extends Controller
{
    /**
     * The fixed login email of every new tenant's first admin. It is never
     * typed by the platform admin, and any `admin_email` sent by a client is
     * ignored.
     */
    public const DEFAULT_ADMIN_EMAIL = 'daykhatapvtltd@gmail.com';

    /**
     * The tenants in use. One still being provisioned is listed here too, so
     * a tenant that is being set up (or got stuck) stays findable.
     */
    public function index(Request $request): Response
    {
        return $this->renderList($request, 'active', [TenantStatus::Active, TenantStatus::Provisioning]);
    }

    /**
     * The suspended tenants. A tenant is never deleted (its records must be
     * retained), so this is where one taken out of use stays.
     */
    public function inactive(Request $request): Response
    {
        return $this->renderList($request, 'inactive', [TenantStatus::Suspended]);
    }

    /**
     * Render a listing of the tenants in the given statuses, each with its
     * domain. Searchable by company name, contact email, or domain, and
     * filterable by status (within the given ones only) and by subscription
     * state (in grace, expired); paginated - fine to load everything
     * unpaginated at today's tenant count, but that breaks down as it grows.
     *
     * @param  'active'|'inactive'  $list
     * @param  list<TenantStatus>  $statuses
     */
    private function renderList(Request $request, string $list, array $statuses): Response
    {
        $search = $request->filled('search') ? trim($request->string('search')->toString()) : null;
        $status = $request->filled('status') ? TenantStatus::tryFrom($request->string('status')->toString()) : null;
        $subscriptionQuery = $request->query('subscription');
        $subscription = is_string($subscriptionQuery) ? SubscriptionState::tryFrom($subscriptionQuery) : null;

        // A status that belongs to the other list is ignored like any other
        // unknown value.
        if (! in_array($status, $statuses, true)) {
            $status = null;
        }

        // "Active" is not offered as a filter, so it is ignored like any other
        // unknown value.
        if ($subscription === SubscriptionState::Active) {
            $subscription = null;
        }

        $tenants = Tenant::query()
            ->with('domains')
            ->whereIn('status', $statuses)
            ->when($search, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('company_name', 'like', "%{$search}%")
                        ->orWhere('contact_email', 'like', "%{$search}%")
                        ->orWhereHas('domains', fn ($query) => $query->where('domain', 'like', "%{$search}%"));
                });
            })
            ->when($status, fn ($query, TenantStatus $status) => $query->where('status', $status))
            ->when($subscription === SubscriptionState::Grace, fn ($query) => $query->inGrace())
            ->when($subscription === SubscriptionState::Expired, fn ($query) => $query->expired())
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $tenants->through(fn (Tenant $tenant): array => [
            'id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'domain' => $tenant->domains->pluck('domain')->join(', '),
            'status' => $tenant->status->value,
            'created_at' => $tenant->created_at?->toDateString(),
            'trial_expired' => $tenant->isTrialExpired(),
            'license_expired' => $tenant->isLicenseExpired(),
            'subscription' => $tenant->subscription()->toArray(),
        ]);

        return Inertia::render('Central/Tenants/Index', [
            'list' => $list,
            'tenants' => $tenants,
            'filters' => [
                'search' => $search,
                'status' => $status?->value,
                'subscription' => $subscription?->value,
            ],
            'statusOptions' => collect($statuses)
                ->map(fn (TenantStatus $status): array => ['value' => $status->value, 'label' => ucfirst($status->value)])
                ->values(),
            'subscriptionOptions' => [
                ['value' => SubscriptionState::Grace->value, 'label' => 'In grace'],
                ['value' => SubscriptionState::Expired->value, 'label' => 'Expired'],
            ],
        ]);
    }

    /**
     * Show the form for creating a new tenant. The module checkboxes start
     * from the same default set a tenant created without a selection gets,
     * except Multiple branches, which a platform admin ticks on purpose
     * (plan 12, BR24).
     */
    public function create(): Response
    {
        return Inertia::render('Central/Tenants/Create', [
            'moduleCatalog' => self::moduleCatalog(),
            'tenantBaseDomain' => self::tenantBaseDomain(),
            'adminEmail' => self::DEFAULT_ADMIN_EMAIL,
            'defaultModules' => UpdateTenantModulesRequest::canonicalModules(
                array_values(array_diff(config('permissions.default_modules', []), ['branches']))
            ),
        ]);
    }

    /**
     * The parent domain tenant subdomains are created under (config
     * `tenancy.tenant_base_domain`), shown as the subdomain field's suffix.
     */
    private static function tenantBaseDomain(): string
    {
        return (string) config('tenancy.tenant_base_domain', 'localhost');
    }

    /**
     * The full domain a new tenant with this subdomain is reached at.
     */
    private static function tenantDomain(string $subdomain): string
    {
        return strtolower($subdomain).'.'.self::tenantBaseDomain();
    }

    /**
     * The module list the central checkbox UI renders, in config order. Built
     * from the catalog on every call (config only, no queries) so the UI can
     * never offer a module the server would reject.
     *
     * @return list<array{key: string, label: string, description: string, always_on: bool, requires: list<string>}>
     */
    private static function moduleCatalog(): array
    {
        $catalog = [];
        foreach (PermissionCatalog::modules() as $key => $module) {
            $catalog[] = [
                'key' => $key,
                'label' => $module['label'],
                'description' => $module['description'],
                'always_on' => $module['always_on'],
                'requires' => $module['requires'],
            ];
        }

        return $catalog;
    }

    /**
     * Provision a new tenant: central tenant + domain records, then a fresh
     * tenant database (created/migrated/seeded, and its first admin user
     * created) asynchronously via the queued TenantCreated job pipeline
     * (see App\Jobs\CreateTenantFirstAdmin and TenancyServiceProvider). The
     * tenant starts out `Provisioning` and only flips to `Active` once that
     * pipeline finishes - see AbortIfTenantSuspended for how requests into a
     * still-provisioning tenant are handled in the meantime.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'subdomain' => [
                'required', 'string', 'max:63', 'regex:/^[a-z0-9-]+$/i',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Domain::where('domain', self::tenantDomain($value))->exists()) {
                        $fail('This subdomain is already taken.');
                    }
                },
            ],
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_password' => ['required', 'string', 'min:8'],
            'nepali_sales_bill_enabled' => ['boolean'],
            ...UpdateTenantModulesRequest::moduleRules(required: false),
        ]);

        // Resolved and stored in the same canonical form as later edits
        // (UpdateTenantModulesRequest::canonicalModules()), and set before
        // save() so the TenantCreated provisioning pipeline already sees the
        // final entitlements. Absent means the default set, the same thing
        // the Tenant creating hook would apply, but made explicit here.
        $enabledModules = UpdateTenantModulesRequest::canonicalModules(
            $validated['enabled_modules'] ?? config('permissions.default_modules', []),
        );

        $connection = DB::connection(config('tenancy.database.central_connection'));
        $connection->beginTransaction();

        $tenant = null;

        try {
            // Instantiated and saved separately (rather than Tenant::create())
            // so $tenant still references the row if the TenantCreated job
            // pipeline (which creates/migrates/seeds the tenant database and
            // creates its first admin) throws partway through its own
            // "created" event listeners.
            $tenant = new Tenant([
                'company_name' => $validated['company_name'],
                'status' => TenantStatus::Provisioning,
                'contact_email' => $validated['contact_email'] ?? null,
                'trial_ends_at' => now()->addDays(PlatformSetting::current()->default_trial_days),
                'enabled_modules' => $enabledModules,
            ]);

            // Not a real column (see Tenant::getCustomColumns()) - swept into
            // the `data` JSON column and read back by App\Jobs\CreateTenantFirstAdmin
            // once the tenant database exists. Hashed here, never stored in
            // plaintext even transiently. `domain` is stashed here (rather
            // than CreateTenantFirstAdmin querying $tenant->domains()->first())
            // because $tenant->save() below fires the TenantCreated pipeline
            // synchronously on the `sync` queue connection (tests) - that
            // pipeline, including CreateTenantFirstAdmin, runs and completes
            // BEFORE the domains()->create() call further down even executes,
            // so a domains() lookup from inside the job would always find
            // nothing at that point.
            $tenant->pending_admin = [
                'name' => $validated['admin_name'],
                'email' => self::DEFAULT_ADMIN_EMAIL,
                'password' => Hash::make($validated['admin_password']),
                'domain' => self::tenantDomain($validated['subdomain']),
                // company_settings only exists once the tenant database is
                // provisioned, so the choice travels with the admin payload.
                'nepali_sales_bill_enabled' => $request->boolean('nepali_sales_bill_enabled'),
            ];

            $tenant->save();

            $tenant->domains()->create([
                'domain' => self::tenantDomain($validated['subdomain']),
            ]);

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            // Best-effort cleanup: a tenant database may already have been
            // created/migrated/seeded synchronously before the failure, so
            // delete the (rolled-back) tenant record to fire TenantDeleted
            // and let the existing job pipeline drop the orphaned database.
            if ($tenant?->exists) {
                $tenant->delete();
            }

            throw $e;
        }

        PlatformAdminActivityLog::record('tenant.create', $tenant, [
            'company_name' => $tenant->company_name,
            'subdomain' => $validated['subdomain'],
            'enabled_modules' => $enabledModules,
        ]);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Tenant provisioning started - it will be ready shortly.');
    }

    /**
     * Display a single tenant along with its domains.
     */
    public function show(Tenant $tenant): Response
    {
        $tenant->load('domains');
        $subscription = $tenant->subscription();

        // Tie-broken by id, not just created_at: platform_admin_activity_logs.
        // created_at has no fractional-second precision, so two entries
        // recorded within the same second (e.g. a fast retry-then-fail loop)
        // would otherwise sort arbitrarily against each other.
        $lastFailure = $tenant->status === TenantStatus::Provisioning || $tenant->provisioning_incomplete
            ? PlatformAdminActivityLog::where('tenant_id', $tenant->id)
                ->where('action', 'provisioning.failed')
                ->latest('created_at')
                ->latest('id')
                ->first()
            : null;

        [$owner, $ownerCandidates] = $this->ownerAndCandidates($tenant);

        return Inertia::render('Central/Tenants/Show', [
            'owner' => $owner,
            'ownerCandidates' => $ownerCandidates,
            'tenant' => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'status' => $tenant->status->value,
                'domains' => $tenant->domains->map(fn (Domain $domain): array => [
                    'id' => $domain->id,
                    'domain' => $domain->domain,
                ]),
                'domain' => $tenant->domains->pluck('domain')->join(', '),
                'contact_email' => $tenant->contact_email,
                'created_at' => $tenant->created_at?->toDateString(),
                'suspended_at' => $tenant->suspended_at?->toDateString(),
                'subscription' => [
                    ...$subscription->toArray(),
                    'default_grace_ends_on' => $subscription->accessEndsOn === null
                        ? null
                        : Subscription::defaultGraceEnd($subscription->accessEndsOn, PlatformSetting::graceDays()),
                ],
                'grace_extended_until' => $tenant->grace_extended_until?->toDateString(),
                'trial_ends_at' => $tenant->trial_ends_at?->toDateString(),
                'trial_expired' => $tenant->isTrialExpired(),
                'license_starts_at' => $tenant->license_starts_at?->toDateString(),
                'license_ends_at' => $tenant->license_ends_at?->toDateString(),
                'license_expired' => $tenant->isLicenseExpired(),
                'provisioning_error' => $lastFailure !== null ? ($lastFailure->metadata['error'] ?? null) : null,
                // Independent of `status` - a tenant can be flagged Active
                // with no database behind it if an earlier provisioning run
                // was interrupted before this check existed (see
                // Tenant::databaseExists()). Not computed while genuinely
                // still Provisioning - that state already has its own
                // error banner/retry flow, and a database not existing yet
                // is completely expected mid-pipeline, not a fault. A database
                // left half built by a failed re-provision counts as missing.
                'database_missing' => $tenant->status !== TenantStatus::Provisioning && $tenant->needsProvisioning(),
                // What the tenant can actually use (always_on and required
                // modules included), so the checkboxes show the real state
                // even for a legacy row stored in non-canonical form.
                'enabled_modules' => $tenant->entitledModules(),
            ],
            'moduleCatalog' => self::moduleCatalog(),
        ]);
    }

    /**
     * The tenant's current owner and the active users that could become the
     * owner, read inside the tenant database for the "Owner" section. A
     * tenant whose database does not exist (failed or pending provisioning)
     * has neither, and any read failure degrades to the same empty result so
     * the Show page itself never 500s.
     *
     * @return array{0: array{id: int, name: string, email: string}|null, 1: list<array{id: int, name: string, email: string, role: string|null}>}
     */
    private function ownerAndCandidates(Tenant $tenant): array
    {
        if (! $tenant->databaseExists()) {
            return [null, []];
        }

        try {
            return $tenant->run(function (): array {
                $owner = User::query()->where('is_owner', true)->orderBy('id')->first();

                $candidates = User::query()
                    ->with('role:id,name')
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get()
                    ->map(fn (User $user): array => [
                        'id' => $user->id,
                        'name' => (string) $user->name,
                        'email' => (string) $user->email,
                        'role' => $user->role?->name,
                    ])
                    ->all();

                return [
                    $owner === null ? null : ['id' => $owner->id, 'name' => (string) $owner->name, 'email' => (string) $owner->email],
                    $candidates,
                ];
            });
        } catch (Throwable) {
            // Tenancy stays initialized when run() throws (e.g. a half-built
            // database without a users table).
            tenancy()->end();

            return [null, []];
        }
    }

    /**
     * Show the form for editing a tenant's company name and contact email.
     * Domain, status, and trial expiry are managed through their own
     * dedicated actions, not this form.
     */
    public function edit(Tenant $tenant): Response
    {
        return Inertia::render('Central/Tenants/Edit', [
            'tenant' => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'contact_email' => $tenant->contact_email,
            ],
        ]);
    }

    /**
     * Update a tenant's company name and/or contact email.
     */
    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],
        ]);

        $tenant->fill($validated);
        $changed = $tenant->getDirty();

        if ($changed !== []) {
            $tenant->save();

            PlatformAdminActivityLog::record('tenant.update', $tenant, ['changed' => $changed]);
        }

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Tenant updated.');
    }

    /**
     * Suspend a tenant, blocking further access to its subdomain. Active
     * tenants only: suspending a still-provisioning one and then resuming it
     * would make it Active without the owner-only forceActive().
     */
    public function suspend(Tenant $tenant): RedirectResponse
    {
        if ($tenant->status !== TenantStatus::Active) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'Only an active tenant can be suspended.');
        }

        $tenant->update(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);

        if ($tenant->contact_email !== null) {
            // Best-effort: a mail failure (e.g. misconfigured SMTP settings)
            // must never block the suspension itself.
            try {
                PlatformMailer::apply();

                Mail::to($tenant->contact_email)->send(new TenantSuspensionMail(
                    companyName: $tenant->company_name,
                    supportEmail: PlatformSetting::current()->support_email,
                ));
            } catch (Throwable) {
                // Intentionally swallowed - see comment above.
            }
        }

        PlatformAdminActivityLog::record('tenant.suspend', $tenant);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Tenant suspended.');
    }

    /**
     * Resume a previously suspended tenant.
     */
    public function resume(Tenant $tenant): RedirectResponse
    {
        if ($tenant->status !== TenantStatus::Suspended) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'Only a suspended tenant can be resumed.');
        }

        $tenant->update(['status' => TenantStatus::Active, 'suspended_at' => null]);

        PlatformAdminActivityLog::record('tenant.resume', $tenant);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Tenant resumed.');
    }

    /**
     * Run provisioning again (App\Jobs\ProvisionTenant) for a tenant stuck in
     * Provisioning after a failed run (see App\Listeners\RecordProvisioningFailure),
     * OR for one whose `status` says Active/Suspended but whose database is
     * missing or only half built. It carries on from whatever the earlier run
     * left behind; pending_admin is only cleared once a run finishes, so a
     * retry still finds it. A tenant that did finish once and then lost its
     * database has none left, so its rebuilt database has no user. Refuses on a tenant with a working
     * database, and while another run is still in progress.
     *
     * Still-Provisioning tenants keep firing the TenantCreated event, whose
     * listener is registered ->shouldBeQueued(true) (see
     * TenancyServiceProvider) - fine for that case, since it's the same
     * fire-and-forget path a fresh signup already goes through. But for an
     * Active/Suspended tenant with a missing database, an admin has already
     * landed on this page specifically to fix a broken tenant right now;
     * silently re-queuing the same pipeline is indistinguishable from doing
     * nothing unless a queue worker happens to be running to drain it (this
     * was confirmed live: jobs from earlier provisioning attempts were
     * sitting unprocessed in the `jobs` table). So that case runs the
     * pipeline inline instead, and reports a real failure immediately rather
     * than leaving the admin to guess.
     */
    public function retryProvisioning(Tenant $tenant): RedirectResponse
    {
        if (! $tenant->needsProvisioning()) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'This tenant already has a database - nothing to retry.');
        }

        if (ProvisionTenant::isRunningFor($tenant)) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'Provisioning is already running for this tenant. If it was interrupted, try again in 30 minutes.');
        }

        $viaQueue = $tenant->status === TenantStatus::Provisioning;

        try {
            if ($viaQueue) {
                event(new TenantCreated($tenant));
            } else {
                dispatch_sync(
                    JobPipeline::make([
                        ProvisionTenant::class,
                    ])->send(fn (): Tenant => $tenant)->executable([$tenant])
                );
            }
        } catch (Throwable $e) {
            // On the sync queue connection a queued run fails right here too,
            // but RecordProvisioningFailure has already logged that one.
            if (! $viaQueue) {
                PlatformAdminActivityLog::record('provisioning.failed', $tenant, ['error' => $e->getMessage()]);
            }

            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', "Provisioning failed: {$e->getMessage()}");
        }

        PlatformAdminActivityLog::record('tenant.retry_provisioning', $tenant);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Provisioning retried.');
    }

    /**
     * Manual escape hatch for a tenant stuck at Provisioning that an admin
     * has independently confirmed is actually fine (database/first admin
     * user genuinely exist) - just flips the status flag, nothing else. Not
     * a substitute for retryProvisioning(): using this on a tenant whose
     * database or admin user were never actually created leaves an Active
     * tenant nobody can log into, which is why it's gated platform-owner
     * (see routes/central-tenants.php) rather than available to support.
     */
    public function forceActive(Tenant $tenant): RedirectResponse
    {
        if ($tenant->status !== TenantStatus::Provisioning) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'Only a still-provisioning tenant can be forced active.');
        }

        if (ProvisionTenant::isRunningFor($tenant)) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'Provisioning is still running for this tenant. Wait for it to finish.');
        }

        // The admin vouches for the database, so a retry must not touch it.
        $tenant->provisioning_incomplete = null;
        $tenant->update(['status' => TenantStatus::Active]);

        PlatformAdminActivityLog::record('tenant.force_active', $tenant);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', 'Tenant marked active.');
    }

    /**
     * Update a tenant's trial expiry. Deliberately its own action/route
     * (gated platform-owner, see routes/central-tenants.php) rather than a
     * field bundled into update() - company_name/contact_email edits are
     * available to any platform admin, but the user asked specifically for
     * trial-expiry management to be owner-only, and splitting the action was
     * the only way to give that its own gate without also restricting the
     * unrelated fields support already edits today.
     *
     * The date is enforced: with no license end date set, it is the tenant's
     * access end, after which the grace period runs and then the tenant
     * becomes read-only (see App\Support\Subscription\Subscription). Changing the
     * access end clears a grace extension.
     */
    public function updateTrial(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'trial_ends_at' => ['nullable', 'date'],
        ]);

        return $this->saveSubscriptionDates(
            $tenant,
            ['trial_ends_at' => $validated['trial_ends_at']],
            'tenant.update_trial',
            'Trial expiry updated.',
        );
    }

    /**
     * Update a tenant's license period (start and end dates). Its own
     * action/route for the same reason as updateTrial(): gated platform-owner
     * (see routes/central-tenants.php), separate from the company_name /
     * contact_email edits any platform admin can make. The end date is
     * enforced: it takes precedence over the trial date as the tenant's access
     * end, after which the grace period runs and then the tenant becomes
     * read-only (see App\Support\Subscription\Subscription). The start date is
     * informational only. Either date may be cleared by submitting it blank.
     */
    public function updateLicense(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'license_starts_at' => ['nullable', 'date'],
            'license_ends_at' => ['nullable', 'date', 'after_or_equal:license_starts_at'],
        ]);

        return $this->saveSubscriptionDates(
            $tenant,
            [
                'license_starts_at' => $validated['license_starts_at'] ?? null,
                'license_ends_at' => $validated['license_ends_at'] ?? null,
            ],
            'tenant.update_license',
            'License period updated.',
        );
    }

    /**
     * Save and log new trial or license dates, saying so when the change
     * cleared a grace extension (see Tenant::syncSubscriptionDates()).
     *
     * @param  array<string, ?string>  $dates
     */
    private function saveSubscriptionDates(Tenant $tenant, array $dates, string $action, string $status): RedirectResponse
    {
        $extension = $tenant->grace_extended_until?->toDateString();

        $tenant->update($dates);

        $cleared = $extension !== null && $tenant->grace_extended_until === null;

        PlatformAdminActivityLog::record($action, $tenant, [
            ...$dates,
            ...($cleared ? ['cleared_grace_extension' => $extension] : []),
        ]);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', $cleared ? "{$status} The grace extension until {$extension} was cleared." : $status);
    }

    /**
     * Extend a tenant's grace period past the default (access end + the
     * platform's grace days), or remove an extension by submitting the date
     * blank. Gated platform-owner (see routes/central-tenants.php), like the
     * trial and license dates it builds on. The extension must be later than
     * the default grace end, so it can never shorten what every tenant gets,
     * and needs a reason, which is kept in the activity log.
     */
    public function updateGrace(Request $request, Tenant $tenant): RedirectResponse
    {
        $accessEndsOn = $tenant->subscription()->accessEndsOn;

        if ($accessEndsOn === null) {
            throw ValidationException::withMessages([
                'grace_extended_until' => 'This tenant has no trial or license end date, so there is no grace period to extend.',
            ]);
        }

        $defaultGraceEndsOn = Subscription::defaultGraceEnd($accessEndsOn, PlatformSetting::graceDays());

        $validated = $request->validate([
            'grace_extended_until' => ['nullable', 'date_format:Y-m-d', "after:{$defaultGraceEndsOn}", 'after_or_equal:today'],
            'reason' => ['nullable', 'required_with:grace_extended_until', 'string', 'max:500'],
        ], [
            'grace_extended_until.after' => "The grace end date must be after the default grace end ({$defaultGraceEndsOn}).",
            'grace_extended_until.after_or_equal' => 'The grace end date cannot be in the past.',
            'reason.required_with' => 'Give a reason for extending the grace period.',
        ]);

        $extendedUntil = $validated['grace_extended_until'] ?? null;

        $tenant->update(['grace_extended_until' => $extendedUntil]);

        PlatformAdminActivityLog::record('tenant.update_grace', $tenant, [
            'grace_extended_until' => $extendedUntil,
            'reason' => $validated['reason'] ?? null,
        ]);

        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', $extendedUntil === null ? 'Grace period extension removed.' : 'Grace period extended.');
    }

    /**
     * Generate a short-lived (5 minute), single-purpose signed URL that logs
     * this platform admin in as the tenant's own admin user, on the
     * tenant's own domain, and send the browser there.
     *
     * The signed URL is validated by the `signed` route middleware on
     * routes/tenant-impersonation.php - it can only ever be used once
     * within its 5-minute window and only for this exact user/tenant, since
     * the signature covers the full URL (including host and the target
     * user's id). Returns Inertia::location() rather than a normal redirect
     * because the target is a different domain: a same-origin Inertia visit
     * can't follow it, so the client is told to perform a full-page,
     * non-XHR navigation instead (Inertia's documented mechanism for
     * external redirects).
     */
    public function impersonate(Tenant $tenant): SymfonyResponse
    {
        $tenant->loadMissing('domains');

        $domain = $tenant->domains->first()?->domain;

        if ($domain === null) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'This tenant has no domain configured.');
        }

        // Checked explicitly (rather than catching the exception the
        // underlying connection attempt would throw) since
        // DatabaseTenancyBootstrapper only actually throws
        // TenantDatabaseDoesNotExistException in local environments - this
        // check is what makes the same guard work in production too, where
        // a missing SQLite file would otherwise be silently auto-created
        // empty by PDO and fail confusingly later instead.
        if (! $tenant->databaseExists()) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', "This tenant's database doesn't exist yet - use \"Re-provision database\" first.");
        }

        $adminUserId = $tenant->run(
            fn (): ?int => User::whereHas('role', fn ($query) => $query->where('slug', 'admin'))->value('id')
        );

        if ($adminUserId === null) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', 'This tenant has no admin user to impersonate.');
        }

        $appUrl = (string) config('app.url');
        $scheme = parse_url($appUrl, PHP_URL_SCHEME) ?: 'http';
        $port = parse_url($appUrl, PHP_URL_PORT);
        $portSuffix = $port !== null ? ":{$port}" : '';

        // Tenant routes aren't registered per-domain (see routes/tenant.php),
        // so route/URL generation has no way to know which tenant's domain
        // to target on its own - forceRootUrl() is how a signed URL destined
        // for a specific tenant's own subdomain is generated from here, on
        // the central domain. The port must be carried over explicitly (e.g.
        // local dev's APP_URL=http://localhost:8000) - parse_url() only
        // returns the scheme, so a bare "{scheme}://{domain}" silently drops
        // it and the signed URL 404s against whatever (if anything) is
        // listening on the default port instead. Reset immediately after so
        // nothing else generated during this request is accidentally scoped
        // to it.
        URL::forceRootUrl("{$scheme}://{$domain}{$portSuffix}");

        $signedUrl = URL::temporarySignedRoute(
            'tenant.impersonate',
            now()->addMinutes(5),
            ['user' => $adminUserId],
        );

        URL::forceRootUrl(null);

        PlatformAdminActivityLog::record('tenant.impersonate', $tenant, [
            'impersonated_user_id' => $adminUserId,
        ]);

        return Inertia::location($signedUrl);
    }
}
