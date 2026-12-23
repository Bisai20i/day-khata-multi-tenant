<?php

namespace App\Support\Printing;

use Illuminate\Support\Facades\Storage;

/**
 * Turns a rendered `pdf.*` view into a page the browser prints (or saves as
 * PDF) itself. Dompdf cannot shape Devanagari: without a font it prints "?",
 * and with one the vowel signs and conjuncts still come out wrong. So any
 * document that carries Nepali text goes to the browser, which shapes it
 * correctly, instead of through dompdf. See PrintablePdf::stream().
 */
class BrowserPrintPage
{
    public static function isNeededFor(string $html): bool
    {
        return preg_match('/\p{Devanagari}/u', $html) === 1;
    }

    /**
     * Adds the Devanagari fonts and screen layout, plus (for a real print,
     * not a preview) the script that opens the print dialog. The script is an
     * external same-origin file because the CSP forbids inline scripts.
     *
     * @param  string|null  $thermalWidth  Roll width such as '80mm', else null for a sheet
     */
    public static function render(string $html, ?string $thermalWidth = null, bool $autoPrint = true): string
    {
        $html = self::inlineLocalImages($html);
        $head = view('pdf.partials.nepali-print', [
            'thermalWidth' => $thermalWidth,
            'screenWidth' => preg_match('/size:[^;}]*landscape/i', $html) === 1 ? '297mm' : '210mm',
        ])->render();
        $html = substr_replace($html, $head.'</head>', (int) stripos($html, '</head>'), strlen('</head>'));

        if (! $autoPrint) {
            return $html;
        }

        return substr_replace($html, '<script src="/js/print-bill.js"></script></body>', (int) strripos($html, '</body>'), strlen('</body>'));
    }

    /**
     * The browser cannot load the logo from the filesystem path dompdf uses,
     * so it becomes a data URI (allowed by the CSP's `img-src data:`). Only
     * files of the public disk are ever read.
     */
    private static function inlineLocalImages(string $html): string
    {
        $disk = Storage::disk('public');
        $root = str_replace('\\', '/', $disk->path(''));

        return (string) preg_replace_callback('/(<img\b[^>]*?\ssrc=")([^"]*)(")/i', function (array $match) use ($disk, $root): string {
            $path = str_replace('\\', '/', html_entity_decode($match[2], ENT_QUOTES));

            if (! str_starts_with($path, $root) || str_contains($path, '..')) {
                return $match[0];
            }

            $file = substr($path, strlen($root));

            return $disk->exists($file)
                ? $match[1].'data:'.$disk->mimeType($file).';base64,'.base64_encode((string) $disk->get($file)).$match[3]
                : $match[0];
        }, $html);
    }
}
