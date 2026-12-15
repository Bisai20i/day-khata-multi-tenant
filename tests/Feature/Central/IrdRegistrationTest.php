<?php

use App\Models\PlatformAdmin;
use App\Support\IrdRegistration\IrdDocumentRegistry;
use App\Support\IrdRegistration\IrdDocumentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'ird_registration.applicant.name' => 'Test Software Pvt. Ltd.',
        'ird_registration.applicant.pan' => '123456789',
        'ird_registration.hosting.provider' => null,
        'ird_registration.hosting.app_url' => 'https://app.example.test',
    ]);
});

test('a guest cannot open the IRD registration page or download documents', function () {
    $this->get(route('central.ird-registration.index'))->assertRedirect(route('login'));
    $this->get(route('central.ird-registration.pdf', 'data-integrity'))->assertRedirect(route('login'));
    $this->get(route('central.ird-registration.zip'))->assertRedirect(route('login'));
});

test('a platform admin sees every document and the fields prefilled from config', function () {
    $admin = PlatformAdmin::factory()->create();

    $this->actingAs($admin, 'platform')
        ->get(route('central.ird-registration.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Central/IrdRegistration/Index')
            ->has('documents', count(IrdDocumentRegistry::DOCUMENTS))
            ->has('fields', count(IrdDocumentRegistry::FIELDS))
            ->where('fields.0.name', 'applicant_name')
            ->where('fields.0.token', 'APPLICANT_NAME')
            ->where('fields.0.value', 'Test Software Pvt. Ltd.')
            ->where('missing', fn ($missing) => collect($missing)->contains('hosting_provider')
                && ! collect($missing)->contains('applicant_name')));
});

test('every registered document file exists and uses only known placeholders', function () {
    $registry = app(IrdDocumentRegistry::class);
    $known = array_map(IrdDocumentRegistry::token(...), array_keys(IrdDocumentRegistry::FIELDS));

    foreach (array_keys(IrdDocumentRegistry::DOCUMENTS) as $slug) {
        $source = $registry->source($slug);

        expect($source)->not->toBe('');

        preg_match_all('/\{\{([A-Z0-9_]+)\}\}/', $source, $matches);

        foreach ($matches[1] as $token) {
            expect($known)->toContain($token);
        }
    }
});

test('the excise statement lists exactly the CBMS fields the payload hardcodes to zero', function () {
    $source = app(IrdDocumentRegistry::class)->source('excise-statement');

    foreach (['excisable_amount', 'excise', 'taxable_sales_hst', 'hst', 'amount_for_esf', 'esf'] as $field) {
        expect($source)->toContain("`{$field}`");
    }
});

test('rendering fills placeholders, escapes values and flags missing fields', function () {
    $registry = app(IrdDocumentRegistry::class);
    $renderer = app(IrdDocumentRenderer::class);

    $html = $renderer->html('schedule-7-data-sheet', $registry->values([
        'hosting_country' => 'Nepal <script>alert(1)</script>',
    ]));

    expect($html)
        ->toContain('Test Software Pvt. Ltd.')
        ->toContain('https://app.example.test')
        ->toContain('Nepal &lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>')
        ->toContain('[to be provided: Hosting provider]')
        ->not->toContain('{{')
        ->not->toContain('IRDFIELD')
        ->toContain('<table>');
});

test('placeholders inside code blocks are filled without markdown escaping', function () {
    $registry = app(IrdDocumentRegistry::class);

    $html = app(IrdDocumentRenderer::class)->html('deployment-runbook', $registry->values([
        'hosting_app_path' => '/srv/day_khata-app',
    ]));

    expect($html)->toContain('cd /srv/day_khata-app')
        ->not->toContain('day\_khata');
});

test('an empty override falls back to config, and the app url falls back to app.url', function () {
    config(['ird_registration.hosting.app_url' => null, 'app.url' => 'https://central.example.test']);

    $values = app(IrdDocumentRegistry::class)->values(['applicant_name' => '   ']);

    expect($values['applicant.name'])->toBe('Test Software Pvt. Ltd.')
        ->and($values['hosting.app_url'])->toBe('https://central.example.test')
        ->and($values['hosting.provider'])->toBeNull();
});

test('a platform admin downloads one document as a PDF with overridden fields', function () {
    $admin = PlatformAdmin::factory()->create();

    $response = $this->actingAs($admin, 'platform')
        ->get(route('central.ird-registration.pdf', ['document' => 'backup-and-recovery', 'hosting_provider' => 'Example Hosting']))
        ->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain('ird-backup-and-recovery.pdf')
        ->and(substr($response->getContent(), 0, 4))->toBe('%PDF');
});

test('an unknown document is a 404', function () {
    $admin = PlatformAdmin::factory()->create();

    $this->actingAs($admin, 'platform')
        ->get(route('central.ird-registration.pdf', 'not-a-document'))
        ->assertNotFound();
});

test('an overlong field override is rejected', function () {
    $admin = PlatformAdmin::factory()->create();

    $this->actingAs($admin, 'platform')
        ->get(route('central.ird-registration.pdf', ['document' => 'data-integrity', 'applicant_name' => str_repeat('a', 256)]))
        ->assertSessionHasErrors('applicant_name');
});

test('the ZIP holds a PDF of every submission document and leaves out internal ones', function () {
    $admin = PlatformAdmin::factory()->create();

    $response = $this->actingAs($admin, 'platform')
        ->get(route('central.ird-registration.zip'))
        ->assertOk()
        ->assertDownload('ird-registration-documents.zip');

    $file = $response->baseResponse;
    expect($file)->toBeInstanceOf(BinaryFileResponse::class);

    $path = $file->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }

    $submission = app(IrdDocumentRegistry::class)->submissionSlugs();

    expect($names)->toHaveCount(count($submission))
        ->and($names[0])->toBe('01-ird-'.$submission[0].'.pdf')
        ->and(implode(',', $names))->not->toContain('deployment-runbook')
        ->and(substr((string) $zip->getFromIndex(0), 0, 4))->toBe('%PDF');

    $zip->close();
    @unlink($path);
});
