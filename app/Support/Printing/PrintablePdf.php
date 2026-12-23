<?php

namespace App\Support\Printing;

use Barryvdh\DomPDF\PDF;
use Illuminate\Http\Response;

/**
 * The app's `Pdf` facade root (bound in AppServiceProvider). Identical to the
 * package's, except that a document with Nepali text is streamed as a page
 * the browser prints, because dompdf cannot shape Devanagari (see
 * BrowserPrintPage). output() and download() always stay real PDF files.
 */
class PrintablePdf extends PDF
{
    /** Widest receipt roll, in points (80mm); anything wider is a sheet. */
    private const MAX_ROLL_WIDTH = 230;

    private string $source = '';

    public function loadHTML(string $string, ?string $encoding = null): PDF
    {
        $this->source = $string;

        parent::loadHTML($string, $encoding);

        return $this;
    }

    public function stream(string $filename = 'document.pdf'): Response
    {
        if (! BrowserPrintPage::isNeededFor($this->source)) {
            return parent::stream($filename);
        }

        return new Response(BrowserPrintPage::render($this->source, $this->rollWidth()), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    /**
     * '58mm' or '80mm' when the document was set to a receipt roll, else null.
     */
    private function rollWidth(): ?string
    {
        $width = $this->dompdf->getPaperSize()[2];

        return $width <= self::MAX_ROLL_WIDTH ? (int) round($width / 72 * 25.4).'mm' : null;
    }
}
