{{-- Appended to the <head> of a document with Nepali text when the browser prints it
     (App\Support\Printing\BrowserPrintPage). Arial stays first so Latin
     text and figures look as before; Devanagari falls through to whichever of
     the system fonts exists. Letter spacing is reset because it breaks
     Devanagari shaping. --}}
<style>
    body, body * {
        font-family: Arial, Helvetica, 'Noto Sans Devanagari', Mangal, 'Nirmala UI', sans-serif !important;
        letter-spacing: normal !important;
    }
    body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    /* Browsers repeat a tfoot on every printed page; dompdf prints totals once, at the end. */
    tfoot { display: table-row-group; }
    tr { page-break-inside: avoid; }
    .copy-note { white-space: normal !important; }
    @if($thermalWidth)
        {{-- Roll length is left to the printer driver. --}}
        @page { margin: 0; }
        body { width: {{ $thermalWidth }}; }
        @media screen { body { margin: 0 auto; } }
    @else
        @media screen { body { max-width: {{ $screenWidth }}; margin: 0 auto; padding: 8mm; } }
    @endif
</style>
