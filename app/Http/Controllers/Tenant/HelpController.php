<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Support\Help\ManualContent;
use App\Support\NepaliCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The in-app Help page and the printable user manual (ird.md T-M1, T-M2).
 *
 * Both render ManualContent::sections(), so the page and the PDF always carry
 * the same text. The manual holds no tenant data; the PDF only borrows the
 * company header from pdf.layout like every other printed document.
 * Authorisation is route middleware.
 */
class HelpController extends Controller
{
    public function index(): InertiaResponse
    {
        return Inertia::render('Tenant/Help/Index', [
            'sections' => ManualContent::sections(),
            'revision' => ManualContent::REVISION,
        ]);
    }

    /**
     * The manual as an A4 PDF download.
     */
    public function manual(): Response
    {
        $today = Carbon::today()->toDateString();

        return Pdf::loadView('pdf.user-manual', [
            'company' => CompanySetting::current(),
            'sections' => ManualContent::sections(),
            'revision' => ManualContent::REVISION,
            'documentNumber' => 'User Manual, revision '.ManualContent::REVISION,
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
        ])->download('day-khata-user-manual.pdf');
    }
}
