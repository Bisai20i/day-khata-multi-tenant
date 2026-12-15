<?php

use App\Enums\FiscalYearStatus;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Branches\NumberingScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
 * IRD numbering guard, both ways (ird.md 16.9 D14, 16.9a T-N1): with IRD
 * mode on a fiscal year cannot move to per-branch numbering, and IRD mode
 * cannot be switched on while any fiscal year numbers per branch.
 */

uses(RefreshDatabase::class);

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function irdNumberingTenant(string $domain, bool $irdMode = false): Tenant
{
    $tenant = Tenant::create([
        'company_name' => 'IRD Numbering Co',
        'enabled_modules' => config('permissions.default_modules'),
    ]);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () use ($irdMode) {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
        CompanySetting::current()->update(['ird_mode_enabled' => $irdMode]);
        // Per-branch numbering needs a series code on every active branch.
        DB::table('branches')->update(['series_code' => 'MN']);
    });

    return $tenant;
}

/**
 * @return array<string, mixed>
 */
function irdNumberingSettingsPayload(bool $irdMode): array
{
    return [
        'company_name' => 'IRD Numbering Co',
        'address' => 'Kathmandu, Nepal',
        'phone' => '01-4123456',
        'email' => 'billing@example.com',
        'pan_vat_number' => '123456789',
        'invoice_footer_note' => 'Thank you',
        'print_paper_size' => 'a4',
        'default_vat_rate' => '13.00',
        'allow_negative_stock' => false,
        'default_store_id' => null,
        'sale_full_prefix' => 'SL',
        'sale_abbreviated_prefix' => 'SLA',
        'sale_pan_prefix' => 'SLP',
        'active_invoice_type' => 'full',
        'purchase_prefix' => 'PU',
        'sale_return_prefix' => 'SR',
        'purchase_return_prefix' => 'PR',
        'ird_mode_enabled' => $irdMode,
    ];
}

test('with IRD mode on a fiscal year cannot be switched to per-branch numbering', function () {
    $tenant = irdNumberingTenant('ird-numbering-refused.tenant-test', irdMode: true);

    $tenant->run(function () {
        $year = FiscalYear::query()->sole();
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();

        expect(fn () => NumberingScope::change($year, FiscalYear::NUMBERING_PER_BRANCH, $owner))
            ->toThrow(InvalidArgumentException::class, 'IRD mode needs one shared invoice sequence');

        expect(FiscalYear::query()->whereKey($year->id)->value('numbering_scope'))->toBe(FiscalYear::NUMBERING_SHARED);
    });
});

test('with IRD mode off the same fiscal year can be switched to per-branch numbering', function () {
    $tenant = irdNumberingTenant('ird-numbering-allowed.tenant-test', irdMode: false);

    $tenant->run(function () {
        $year = FiscalYear::query()->sole();
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();

        expect(NumberingScope::change($year, FiscalYear::NUMBERING_PER_BRANCH, $owner))->toBeTrue()
            ->and(FiscalYear::query()->whereKey($year->id)->value('numbering_scope'))->toBe(FiscalYear::NUMBERING_PER_BRANCH);
    });
});

test('IRD mode cannot be switched on while a fiscal year numbers per branch', function () {
    $tenant = irdNumberingTenant('ird-numbering-central-refused.tenant-test');
    $tenant->run(fn () => DB::table('fiscal_years')->update(['numbering_scope' => FiscalYear::NUMBERING_PER_BRANCH]));

    $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
        ->put('http://localhost'.route('central.tenants.settings.update', $tenant, false), irdNumberingSettingsPayload(true))
        ->assertSessionHasErrors('ird_mode_enabled');

    expect($tenant->run(fn () => CompanySetting::irdModeEnabled()))->toBeFalse();
});

test('IRD mode can be switched on while every fiscal year uses shared numbering', function () {
    $tenant = irdNumberingTenant('ird-numbering-central-allowed.tenant-test');

    $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
        ->put('http://localhost'.route('central.tenants.settings.update', $tenant, false), irdNumberingSettingsPayload(true))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($tenant->run(fn () => CompanySetting::irdModeEnabled()))->toBeTrue();
});
