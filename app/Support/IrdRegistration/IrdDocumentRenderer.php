<?php

namespace App\Support\IrdRegistration;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Turns an IRD registration document's markdown into HTML / PDF / a ZIP of
 * PDFs, filling its {{TOKEN}} placeholders from IrdDocumentRegistry values.
 *
 * Placeholders are swapped for inert sentinels before the markdown is
 * rendered and for HTML-escaped values afterwards, so a value can neither
 * inject markup nor be mangled by markdown escaping inside code blocks. Raw
 * HTML in the markdown itself is escaped too (html_input = escape).
 */
class IrdDocumentRenderer
{
    public function __construct(private IrdDocumentRegistry $registry) {}

    /**
     * @param  array<string, string|null>  $values  keyed by config key (IrdDocumentRegistry::values())
     */
    public function html(string $slug, array $values): string
    {
        $replacements = [];
        $sentinels = [];
        $index = 0;

        foreach (IrdDocumentRegistry::FIELDS as $key => $label) {
            $sentinel = 'IRDFIELD'.$index.'X';
            $index++;

            $sentinels['{{'.IrdDocumentRegistry::token($key).'}}'] = $sentinel;
            $value = $values[$key] ?? null;
            $replacements[$sentinel] = $value !== null
                ? e($value)
                : '<span class="missing-field">[to be provided: '.e($label).']</span>';
        }

        $markdown = strtr($this->registry->source($slug), $sentinels);

        $html = Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);

        return strtr($html, $replacements);
    }

    /**
     * @param  array<string, string|null>  $values
     */
    public function pdf(string $slug, array $values): DomPdf
    {
        $today = now()->toDateString();

        return Pdf::loadView('pdf.ird-document', [
            // pdf.layout reads these off a CompanySetting; there is no tenant
            // on the central domain, so a plain object carries the applicant.
            'company' => (object) [
                'company_name' => $values['applicant.name'] ?? 'IRD Registration',
                'logo_path' => null,
                'invoice_footer_note' => null,
                'print_paper_size' => 'a4',
            ],
            'documentNumber' => $this->registry->title($slug),
            'documentDate' => $today,
            'dateAd' => $today,
            'title' => $this->registry->title($slug),
            'values' => $values,
            'html' => $this->html($slug, $values),
        ]);
    }

    public function pdfFilename(string $slug): string
    {
        return 'ird-'.$slug.'.pdf';
    }

    /**
     * Writes every submission document as a PDF into a temporary ZIP file and
     * returns its path; the caller deletes it after sending.
     *
     * On any failure (open, a PDF render, or the final close() that actually
     * writes the archive) the half-written temp file is removed and the
     * archive handle released before the exception propagates, so a failed
     * download never leaks a file in the system temp directory.
     *
     * @param  array<string, string|null>  $values
     */
    public function zip(array $values): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ird-docs-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file for the ZIP archive.');
        }

        $zip = new ZipArchive;
        $open = false;

        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the ZIP archive for writing.');
            }

            $open = true;

            foreach ($this->registry->submissionSlugs() as $position => $slug) {
                $prefix = str_pad((string) ($position + 1), 2, '0', STR_PAD_LEFT);

                if (! $zip->addFromString($prefix.'-'.$this->pdfFilename($slug), $this->pdf($slug, $values)->output())) {
                    throw new RuntimeException("Could not add {$slug} to the ZIP archive.");
                }
            }

            $open = false;

            if (! $zip->close()) {
                throw new RuntimeException('Could not write the ZIP archive.');
            }
        } catch (Throwable $e) {
            if ($open) {
                try {
                    $zip->close();
                } catch (Throwable) {
                    // The original failure is the one worth reporting.
                }
            }

            if (is_file($path)) {
                @unlink($path);
            }

            throw $e;
        }

        return $path;
    }
}
