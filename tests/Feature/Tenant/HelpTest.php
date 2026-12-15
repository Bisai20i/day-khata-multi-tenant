<?php

use App\Enums\FiscalYearStatus;
use App\Models\FiscalYear;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Help\ManualContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Tenancy stays initialized after an HTTP call inside one test process, so
 * revert to the central connection for RefreshDatabase's teardown.
 */
afterEach(function () {
    tenancy()->end();
});

/**
 * A tenant with an open fiscal year and its owner (owner@example.com /
 * password). Nothing else: the manual holds no tenant data.
 *
 * @return array{0: Tenant, 1: string}
 */
function helpTestTenant(): array
{
    $domain = 'help-'.Str::lower(Str::random(8)).'.tenant-test';
    $tenant = Tenant::create(['company_name' => 'Help Test Traders']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
    });

    return [$tenant, $domain];
}

test('the owner sees the help page with every manual section', function () {
    [$tenant, $domain] = helpTestTenant();
    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $sections = ManualContent::sections();

    $this->get("http://{$domain}/help")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Help/Index')
            ->has('sections', count($sections))
            ->where('sections.0.id', $sections[0]['id'])
            ->where('sections.0.title', $sections[0]['title'])
            ->where('revision', ManualContent::REVISION));

    $tenant->delete();
});

test('the owner downloads the manual as a PDF attachment', function () {
    [$tenant, $domain] = helpTestTenant();
    $this->post("http://{$domain}/login", ['email' => 'owner@example.com', 'password' => 'password']);

    $response = $this->get("http://{$domain}/help/manual")->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($response->headers->get('Content-Disposition'))->toContain('day-khata-user-manual.pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();

    $tenant->delete();
});

test('help.view opens the page and the PDF; a user without it gets 403 on both', function () {
    [$tenant, $domain] = helpTestTenant();

    $reader = $tenant->run(fn () => userWithPermissions(['help.view']));
    $outsider = $tenant->run(fn () => userWithPermissions(['sales.view']));

    $this->actingAs($reader, 'web');
    tenancy()->end();
    $this->get("http://{$domain}/help")->assertOk();
    tenancy()->end();
    $this->get("http://{$domain}/help/manual")->assertOk();

    auth()->forgetGuards();
    $this->actingAs($outsider, 'web');
    tenancy()->end();
    $this->get("http://{$domain}/help")->assertForbidden();
    tenancy()->end();
    $this->get("http://{$domain}/help/manual")->assertForbidden();

    $tenant->delete();
});

test('a guest is sent to the login page', function () {
    [$tenant, $domain] = helpTestTenant();

    $this->get("http://{$domain}/help")->assertRedirect("http://{$domain}/login");
    tenancy()->end();
    $this->get("http://{$domain}/help/manual")->assertRedirect("http://{$domain}/login");

    $tenant->delete();
});

test('every manual section is complete and has a unique anchor', function () {
    $sections = ManualContent::sections();

    expect($sections)->not->toBeEmpty();

    foreach ($sections as $section) {
        expect($section['id'])->toMatch('/^[a-z0-9-]+$/')
            ->and(trim($section['title']))->not->toBe('')
            ->and(trim($section['intro']))->not->toBe('')
            ->and($section['points'])->toBeArray();
    }

    $ids = array_column($sections, 'id');
    expect(array_unique($ids))->toHaveCount(count($ids));
});

test('the manual states the IRD rules and the unsupported-tax statement', function () {
    $text = collect(ManualContent::sections())
        ->map(fn (array $section) => implode(' ', [$section['title'], $section['intro'], ...$section['points'], $section['note'] ?? '']))
        ->implode(' ');

    // T-N11: the excise / HST / ESF statement, and that CBMS sends those fields as zero.
    expect($text)->toContain('does not support taxpayers who must charge excise duty, health service tax (HST) or education service fee (ESF)')
        ->and($text)->toContain('excise, HST and ESF fields are always sent as zero')
        // Reprint stamp wording matches pdf.layout / PrintLog.
        ->and($text)->toContain('Copy of Original - 1')
        // Cancel reason minimum in IRD mode (Sale::cancel, SalesCorrectionService::REASON_MIN).
        ->and($text)->toContain('at least 10 characters')
        // Abbreviated invoice ceiling (Sale::ABBREVIATED_INVOICE_CEILING).
        ->and($text)->toContain('NPR 10,000.00');
});
