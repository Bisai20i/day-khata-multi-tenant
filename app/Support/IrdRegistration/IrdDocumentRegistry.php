<?php

namespace App\Support\IrdRegistration;

use Illuminate\Support\Facades\File;

/**
 * Lists the IRD registration documents (resources/ird-documents/*.md) and the
 * applicant/hosting fields their {{TOKEN}} placeholders resolve from.
 *
 * Field values come from config/ird_registration.php, grouped as
 * applicant / software / hosting; the placeholder for config key
 * "hosting.php_version" is {{HOSTING_PHP_VERSION}}. A caller (the central
 * registration page) may override any field for one download without saving.
 */
class IrdDocumentRegistry
{
    /**
     * @var array<string, array{title: string, file: string, description: string, submit: bool}>
     */
    public const DOCUMENTS = [
        'equipment-specification' => [
            'title' => 'Equipment and Software Specification',
            'file' => 'equipment-specification.md',
            'description' => 'Server hardware, system software and application components.',
            'submit' => true,
        ],
        'system-architecture' => [
            'title' => 'System Architecture',
            'file' => 'system-architecture.md',
            'description' => 'Layers, multi-tenancy, security and the invoice document flow.',
            'submit' => true,
        ],
        'data-integrity' => [
            'title' => 'Data Integrity and Audit Controls',
            'file' => 'data-integrity.md',
            'description' => 'Numbering, locking, cancellation, delete protection and the audit trail.',
            'submit' => true,
        ],
        'backup-and-recovery' => [
            'title' => 'Backup and Recovery Procedure',
            'file' => 'backup-and-recovery.md',
            'description' => 'Backup location, schedule, retention and the manual restore steps.',
            'submit' => true,
        ],
        'schedule-7-data-sheet' => [
            'title' => 'Schedule 7 Data Sheet',
            'file' => 'schedule-7-data-sheet.md',
            'description' => 'Hosting, database and SSL facts for the tripartite agreement.',
            'submit' => true,
        ],
        'hosting-checklist' => [
            'title' => 'Hosting Checklist',
            'file' => 'hosting-checklist.md',
            'description' => 'Server in Nepal, prior notice to the IRD and IRD inspection access.',
            'submit' => true,
        ],
        'excise-statement' => [
            'title' => 'Excise, HST and ESF Statement',
            'file' => 'excise-statement.md',
            'description' => 'The software does not support excise, health service tax or ESF taxpayers.',
            'submit' => true,
        ],
        'deployment-runbook' => [
            'title' => 'Deployment Runbook',
            'file' => 'deployment-runbook.md',
            'description' => 'Internal: server setup, environment, cron, queue worker and deploy steps.',
            'submit' => false,
        ],
    ];

    /**
     * Config key => human label, in display order.
     *
     * @var array<string, string>
     */
    public const FIELDS = [
        'applicant.name' => 'Applicant (company) name',
        'applicant.pan' => 'Applicant PAN',
        'applicant.address' => 'Applicant address',
        'applicant.phone' => 'Applicant phone',
        'applicant.email' => 'Applicant email',
        'applicant.contact_person' => 'Contact person',
        'software.name' => 'Software name',
        'software.version' => 'Software version',
        'hosting.provider' => 'Hosting provider',
        'hosting.provider_registration' => 'Hosting provider registration (Nepal)',
        'hosting.country' => 'Server country',
        'hosting.server_location' => 'Server location (data centre)',
        'hosting.server_os' => 'Server operating system',
        'hosting.web_server' => 'Web server',
        'hosting.php_version' => 'PHP version',
        'hosting.db_engine' => 'Database engine',
        'hosting.db_version' => 'Database version',
        'hosting.app_url' => 'Application URL',
        'hosting.app_path' => 'Application directory on the server',
        'hosting.ssl_provider' => 'TLS certificate issuer',
        'hosting.cpu' => 'Processor',
        'hosting.memory' => 'Memory (RAM)',
        'hosting.storage' => 'Storage',
        'hosting.offsite_backup' => 'Off-site backup location',
        'hosting.ird_access_contact' => 'IRD inspection contact',
    ];

    public const MAX_FIELD_LENGTH = 255;

    /**
     * @return list<array{slug: string, title: string, description: string, submit: bool}>
     */
    public function documents(): array
    {
        $documents = [];

        foreach (self::DOCUMENTS as $slug => $document) {
            $documents[] = [
                'slug' => $slug,
                'title' => $document['title'],
                'description' => $document['description'],
                'submit' => $document['submit'],
            ];
        }

        return $documents;
    }

    public function has(string $slug): bool
    {
        return array_key_exists($slug, self::DOCUMENTS);
    }

    public function title(string $slug): string
    {
        return self::DOCUMENTS[$slug]['title'];
    }

    /**
     * Slugs bundled into the ZIP for submission (internal documents excluded).
     *
     * @return list<string>
     */
    public function submissionSlugs(): array
    {
        return array_keys(array_filter(self::DOCUMENTS, fn (array $document): bool => $document['submit']));
    }

    /**
     * Raw markdown source of one document.
     */
    public function source(string $slug): string
    {
        return File::get(resource_path('ird-documents/'.self::DOCUMENTS[$slug]['file']));
    }

    /**
     * Request/input name for a config key: "hosting.php_version" => "hosting_php_version".
     */
    public static function inputName(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    /**
     * Placeholder token for a config key: "hosting.php_version" => "HOSTING_PHP_VERSION".
     */
    public static function token(string $key): string
    {
        return strtoupper(self::inputName($key));
    }

    /**
     * Field values keyed by config key: config/ird_registration.php first, then
     * any non-empty override (keyed by input name). Empty values are null.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, string|null>
     */
    public function values(array $overrides = []): array
    {
        $values = [];

        foreach (array_keys(self::FIELDS) as $key) {
            $value = $overrides[self::inputName($key)] ?? config('ird_registration.'.$key);

            if (! is_scalar($value) || trim((string) $value) === '') {
                $value = $key === 'hosting.app_url' ? config('app.url') : null;
            }

            $values[$key] = is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        }

        return $values;
    }

    /**
     * Config keys that are still empty.
     *
     * @param  array<string, string|null>  $values
     * @return list<string>
     */
    public function missing(array $values): array
    {
        return array_keys(array_filter($values, fn (?string $value): bool => $value === null));
    }

    /**
     * The form shown on the central page.
     *
     * @param  array<string, string|null>  $values
     * @return list<array{name: string, token: string, label: string, value: string, group: string}>
     */
    public function fields(array $values): array
    {
        $fields = [];

        foreach (self::FIELDS as $key => $label) {
            $fields[] = [
                'name' => self::inputName($key),
                'token' => self::token($key),
                'label' => $label,
                'value' => $values[$key] ?? '',
                'group' => explode('.', $key)[0],
            ];
        }

        return $fields;
    }
}
