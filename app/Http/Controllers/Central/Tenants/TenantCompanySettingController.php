<?php

namespace App\Http\Controllers\Central\Tenants;

use App\Enums\FiscalYearStatus;
use App\Enums\VoucherType;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\JournalVoucher;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\VoucherSequence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Manages a tenant's own CompanySetting singleton from the central (platform
 * admin) panel - tenants have no access to their own settings any more (see
 * the now-deleted App\Http\Controllers\Tenant\Admin\SettingsController and
 * routes/tenant-settings.php). Every read/write here runs against the
 * target tenant's own database via Tenant::run() (same pattern as
 * TenantUserController::index()), which switches the DB connection and
 * initializes tenancy - so tenant()/tenant('id') helpers still resolve
 * correctly - for the duration of the closure.
 */
class TenantCompanySettingController extends Controller
{
    /**
     * The 'public' disk is never made tenant-aware (see config/tenancy.php's
     * bootstrappers docblock - FilesystemTenancyBootstrapper is deliberately
     * disabled), so every tenant shares the same physical storage/app/public
     * root. Logos are namespaced under tenant-logos/{tenant_id}/ manually to
     * avoid collisions between tenants, mirroring ItemController's own
     * storeImage() convention for the same reason.
     */
    private const LOGO_DISK = 'public';

    /**
     * Every independently numbered, customer- or supplier-facing document
     * series: the settings column holding its prefix, and the VoucherType
     * whose sequence hands out its numbers.
     *
     * Two series must never share a prefix - "SL-7" printed on two different
     * documents is indistinguishable on paper and in the VAT book - so these
     * columns are validated as a distinct set in update(), and this is also
     * the list the "Invoice numbering" panel walks to show each series' next
     * number.
     *
     * @var array<string, array{label: string, type: VoucherType}>
     */
    private const NUMBERED_SERIES = [
        'sale_full_prefix' => ['label' => 'Full tax invoice', 'type' => VoucherType::Sale],
        'sale_abbreviated_prefix' => ['label' => 'Abbreviated tax invoice', 'type' => VoucherType::SaleAbbreviated],
        'sale_pan_prefix' => ['label' => 'PAN invoice', 'type' => VoucherType::SalePan],
        'purchase_prefix' => ['label' => 'Purchase', 'type' => VoucherType::Purchase],
        'sale_return_prefix' => ['label' => 'Credit note (sales return)', 'type' => VoucherType::SaleReturn],
        'purchase_return_prefix' => ['label' => 'Debit note (purchase return)', 'type' => VoucherType::PurchaseReturn],
    ];

    public function edit(Tenant $tenant): Response|RedirectResponse
    {
        // See TenantController::impersonate() for why this is checked
        // explicitly rather than caught as an exception from run() itself.
        if (! $tenant->databaseExists()) {
            return redirect()
                ->route('central.tenants.show', $tenant)
                ->with('status', "This tenant's database doesn't exist yet - use \"Re-provision database\" first.");
        }

        // Every value returned here must be a plain array, not an Eloquent
        // model/collection: Inertia doesn't serialize props until the router
        // converts the response (see PropsResolver), which happens after
        // this run() closure returns and tenancy has already ended. A model
        // fetched on the 'tenant' connection still carries that connection
        // name, so serializing it later (e.g. its timestamps) would reach
        // for a connection reconnectToCentral() already purged, throwing
        // "Database connection [tenant] not configured."
        [$settings, $stores, $invoiceNumbering, $cbms] = $tenant->run(function () {
            $settings = CompanySetting::current();
            $invoiceNumbering = $this->invoiceNumbering($settings);

            return [
                $settings->toArray(),
                Store::where('is_active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
                $invoiceNumbering,
                // The CBMS password is write-only: only whether one is stored
                // ever leaves the server (it is also #[Hidden] on the model).
                [
                    'enabled' => (bool) $settings->cbms_enabled,
                    'username' => $settings->cbms_username,
                    'has_password' => $settings->hasCbmsPassword(),
                    'sync_mode' => $settings->cbms_sync_mode,
                ],
            ];
        });

        return Inertia::render('Central/Tenants/Settings/Edit', [
            'tenant' => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
            ],
            'settings' => $settings,
            'stores' => $stores,
            'invoiceNumbering' => $invoiceNumbering,
            'cbms' => $cbms,
        ]);
    }

    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        // The CBMS password is taken out of the request BEFORE validation: a
        // failed validation flashes the request input into the session, and
        // only password/current_password/password_confirmation are exempt from
        // that by default - this secret must never be written there.
        $cbmsPassword = $this->pullCbmsPassword($request);

        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'pan_vat_number' => ['nullable', 'string', 'max:255'],
            'invoice_footer_note' => ['nullable', 'string', 'max:2000'],
            'print_paper_size' => ['nullable', 'in:a4,a5,58mm,80mm'],
            // decimal:0,2 on top of the range check: default_vat_rate is cast
            // through App\Casts\Decimal, which throws rather than silently
            // rounding a third decimal away, so the form has to reject 13.005
            // with a field error instead of letting it reach the model.
            'default_vat_rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'allow_negative_stock' => ['boolean'],
            // Plain 'exists:stores,id' would run against the central
            // connection, which has no stores table at all - stores only
            // exist per-tenant. Check existence inside the tenant's own
            // database instead.
            'default_store_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($tenant): void {
                    if ($tenant->run(fn () => ! Store::whereKey($value)->exists())) {
                        $fail('The selected store does not exist for this tenant.');
                    }
                },
            ],
            'sale_full_prefix' => ['required', 'string', 'max:20'],
            'sale_abbreviated_prefix' => ['required', 'string', 'max:20'],
            'sale_pan_prefix' => ['required', 'string', 'max:20'],
            // The invoice type a business issues is fixed by how it's
            // registered with IRD, set here by the platform admin. The one
            // exception is 'both' (ABIT + Full Tax), where the cashier picks
            // full or abbreviated per sale (see App\Models\Sale::post()).
            'active_invoice_type' => ['required', 'in:full,abbreviated,pan,both'],
            'purchase_prefix' => ['required', 'string', 'max:20'],
            'sale_return_prefix' => ['required', 'string', 'max:20'],
            'purchase_return_prefix' => ['required', 'string', 'max:20'],
            // Absent from the request leaves the stored value untouched.
            'ird_mode_enabled' => ['boolean'],
            'nepali_sales_bill_enabled' => ['boolean'],
            // IRD CBMS credentials. Absent keys leave the stored value
            // untouched; the password is handled separately (write-only).
            'cbms_enabled' => ['boolean'],
            'cbms_username' => ['nullable', 'string', 'max:100'],
        ]);

        $this->assertPrefixesAreDistinct($data);
        $this->assertIrdModeHasSharedNumbering($data, $tenant);

        // Tenant::run() has no try/finally, so an exception thrown inside it
        // would leave tenancy initialized: errors are returned out of the
        // closure and thrown after it, like setStartingNumber() does.
        $cbmsErrors = $tenant->run(function () use ($data, $cbmsPassword): array {
            $settings = CompanySetting::current();

            $errors = $this->cbmsErrors($data, $cbmsPassword, $settings);

            if ($errors !== []) {
                return $errors;
            }

            // A blank password means "keep the stored one" - never overwrite
            // the secret with an empty value.
            if ($cbmsPassword !== null) {
                $data['cbms_password'] = $cbmsPassword;
            }

            $settings->update($data);

            return [];
        });

        if ($cbmsErrors !== []) {
            throw ValidationException::withMessages($cbmsErrors);
        }

        return redirect()->route('central.tenants.settings.edit', $tenant)->with('status', 'Settings updated.');
    }

    /**
     * Sets the number the next document of one series will be issued under, so
     * a tenant migrating mid-year from another system carries on from where
     * their old books stopped instead of restarting at 1 (audit P1, "No
     * starting invoice number setting").
     *
     * VoucherSequence::setStartingNumber() refuses once that series has
     * numbered anything in the year - moving the counter after that either
     * duplicates a printed number or leaves a hole in a legally gapless
     * series.
     */
    public function setStartingNumber(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'voucher_type' => ['required', Rule::in($this->numberedVoucherTypeValues())],
            'next_number' => ['required', 'integer', 'min:1', 'max:99999999'],
        ]);

        $error = $tenant->run(function () use ($data) {
            $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

            if (! $fiscalYear) {
                return 'No fiscal year is open, so there is nothing to number yet.';
            }

            try {
                VoucherSequence::setStartingNumber($fiscalYear, VoucherType::from($data['voucher_type']), $data['next_number']);
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['next_number' => $error]);
        }

        return redirect()->route('central.tenants.settings.edit', $tenant)->with('status', 'Starting number updated.');
    }

    /**
     * Kept separate from update() so uploading a logo doesn't require
     * re-submitting (and re-validating) the whole settings form.
     */
    public function uploadLogo(Request $request, Tenant $tenant): RedirectResponse
    {
        $request->validate([
            'logo' => ['required', 'image', 'max:2048'],
        ]);

        $tenant->run(function () use ($request, $tenant): void {
            $settings = CompanySetting::current();

            if ($settings->logo_path) {
                Storage::disk(self::LOGO_DISK)->delete($settings->logo_path);
            }

            $path = $request->file('logo')->store('tenant-logos/'.$tenant->id, self::LOGO_DISK);

            $settings->update(['logo_path' => $path]);
        });

        return redirect()->route('central.tenants.settings.edit', $tenant)->with('status', 'Logo updated.');
    }

    /**
     * Compared case-insensitively and trimmed: "sl" and "SL " print the same
     * thing, so treating them as different would defeat the check.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertPrefixesAreDistinct(array $data): void
    {
        $seen = [];
        $duplicates = [];

        foreach (array_keys(self::NUMBERED_SERIES) as $column) {
            $normalised = strtolower(trim((string) $data[$column]));

            if (isset($seen[$normalised])) {
                $duplicates[$column] = 'Each document series needs its own prefix; this one is already used by another series.';

                continue;
            }

            $seen[$normalised] = $column;
        }

        if ($duplicates !== []) {
            throw ValidationException::withMessages($duplicates);
        }
    }

    /**
     * Removes cbms_password from the request (every input bag) and returns it,
     * or null when it was absent or blank. Returned as-is, not trimmed: a
     * password may legitimately start or end with a space.
     */
    private function pullCbmsPassword(Request $request): ?string
    {
        $value = $request->input('cbms_password');

        $request->request->remove('cbms_password');
        $request->query->remove('cbms_password');

        if ($request->isJson()) {
            $request->json()->remove('cbms_password');
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || mb_strlen($value) > 255) {
            throw ValidationException::withMessages([
                'cbms_password' => 'The CBMS password must be text of at most 255 characters.',
            ]);
        }

        return trim($value) === '' ? null : $value;
    }

    /**
     * CBMS can only be on when it has everything it needs to push an invoice:
     * a username, a stored password and the seller PAN. Judged on the state
     * the settings WILL have after this request (request values over stored
     * ones), so neither enabling an incomplete setup nor blanking a field of
     * an already-enabled one gets through. Returns the field errors (empty when
     * fine) rather than throwing, so it is safe inside the tenant's run().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function cbmsErrors(array $data, ?string $newPassword, CompanySetting $settings): array
    {
        $enabled = array_key_exists('cbms_enabled', $data) ? (bool) $data['cbms_enabled'] : (bool) $settings->cbms_enabled;

        if (! $enabled) {
            return [];
        }

        $errors = [];

        $username = array_key_exists('cbms_username', $data) ? $data['cbms_username'] : $settings->cbms_username;
        if (trim((string) $username) === '') {
            $errors['cbms_username'] = 'A CBMS username is required to enable CBMS.';
        }

        if ($newPassword === null && ! $settings->hasCbmsPassword()) {
            $errors['cbms_password'] = 'A CBMS password is required to enable CBMS.';
        }

        $pan = array_key_exists('pan_vat_number', $data) ? $data['pan_vat_number'] : $settings->pan_vat_number;
        if (trim((string) $pan) === '') {
            $errors['cbms_enabled'] = 'Set the seller PAN/VAT number before enabling CBMS.';
        }

        return $errors;
    }

    /**
     * IRD mode needs a single gapless invoice sequence, which a per_branch
     * fiscal year (one series per branch) cannot give. Only checked when the
     * request is turning the mode on.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertIrdModeHasSharedNumbering(array $data, Tenant $tenant): void
    {
        if (! ($data['ird_mode_enabled'] ?? false)) {
            return;
        }

        $perBranch = $tenant->run(
            fn () => FiscalYear::query()->where('numbering_scope', FiscalYear::NUMBERING_PER_BRANCH)->exists(),
        );

        if ($perBranch) {
            throw ValidationException::withMessages([
                'ird_mode_enabled' => 'IRD mode needs one shared invoice sequence; switch the fiscal year to shared numbering first.',
            ]);
        }
    }

    /**
     * The next number each series will issue in the open fiscal year, plus
     * whether that number can still be changed. Must run inside the
     * tenant's own Tenant::run() closure (see callers) - it queries
     * FiscalYear/JournalVoucher/VoucherSequence, all tenant-scoped models.
     *
     * @return array<int, array{voucher_type: string, label: string, prefix: string, next_number: int, can_set: bool, fiscal_year: string|null}>
     */
    private function invoiceNumbering(CompanySetting $settings): array
    {
        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

        $rows = [];

        // A per_branch year (plan 12, BR20) has one series per branch, so one
        // next number means nothing there; the rows say so and are locked.
        $perBranch = $fiscalYear?->usesPerBranchNumbering() ?? false;

        foreach (self::NUMBERED_SERIES as $column => $series) {
            if ($perBranch) {
                $rows[] = [
                    'voucher_type' => $series['type']->value,
                    'label' => $series['label'],
                    'prefix' => (string) $settings->{$column},
                    'next_number' => null,
                    'can_set' => false,
                    'fiscal_year' => $fiscalYear->name,
                    'per_branch' => true,
                ];

                continue;
            }

            $nextNumber = $fiscalYear ? VoucherSequence::nextNumberFor($fiscalYear, $series['type']) : 1;

            $rows[] = [
                'voucher_type' => $series['type']->value,
                'label' => $series['label'],
                'prefix' => (string) $settings->{$column},
                'next_number' => $nextNumber,
                // A per_branch year (plan 12, BR20) refuses a starting number.
                'can_set' => $fiscalYear !== null && ! $fiscalYear->usesPerBranchNumbering() && ! JournalVoucher::query()
                    ->where('fiscal_year_id', $fiscalYear->id)
                    ->where('voucher_type', $series['type'])
                    ->exists(),
                'fiscal_year' => $fiscalYear?->name,
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function numberedVoucherTypeValues(): array
    {
        return array_map(
            static fn (array $series): string => $series['type']->value,
            array_values(self::NUMBERED_SERIES),
        );
    }
}
