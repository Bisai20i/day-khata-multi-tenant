{{-- Appended to the <head> of the sales bill when it is printed in Nepali by the
     browser (App\Support\Printing\NepaliSalesBill). Arial stays first so Latin
     text and figures look as before; Devanagari falls through to whichever of
     the system fonts exists. Letter spacing is reset because it breaks
     Devanagari shaping. --}}
<style>
    body, body * {
        font-family: Arial, Helvetica, 'Noto Sans Devanagari', Mangal, 'Nirmala UI', sans-serif !important;
        letter-spacing: normal !important;
    }
    body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .copy-note { white-space: normal !important; }
    @if($thermalWidth)
        {{-- Roll length is left to the printer driver. --}}
        @page { margin: 0; }
        body { width: {{ $thermalWidth }}; }
        @media screen { body { margin: 0 auto; } }
    @else
        @media screen { body { max-width: 210mm; margin: 0 auto; padding: 8mm; } }
    @endif
</style>
