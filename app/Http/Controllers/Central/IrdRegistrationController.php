<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Support\IrdRegistration\IrdDocumentRegistry;
use App\Support\IrdRegistration\IrdDocumentRenderer;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * IRD software-registration paperwork (Schedules 3 and 7): lists the
 * documents in resources/ird-documents and downloads them as PDF, singly or
 * as one ZIP. Applicant/hosting fields default to config/ird_registration.php
 * and may be overridden per download through the query string; nothing is
 * saved. Platform-admin only (auth:platform, see the central route file).
 */
class IrdRegistrationController extends Controller
{
    public function __construct(
        private IrdDocumentRegistry $registry,
        private IrdDocumentRenderer $renderer,
    ) {}

    public function index(): Response
    {
        $values = $this->registry->values();

        return Inertia::render('Central/IrdRegistration/Index', [
            'documents' => $this->registry->documents(),
            'fields' => $this->registry->fields($values),
            'missing' => array_map(IrdDocumentRegistry::inputName(...), $this->registry->missing($values)),
        ]);
    }

    public function pdf(Request $request, string $document): HttpResponse
    {
        abort_unless($this->registry->has($document), 404);

        $values = $this->registry->values($this->validatedOverrides($request));

        return $this->renderer->pdf($document, $values)->download($this->renderer->pdfFilename($document));
    }

    public function zip(Request $request): BinaryFileResponse
    {
        $values = $this->registry->values($this->validatedOverrides($request));

        return response()
            ->download($this->renderer->zip($values), 'ird-registration-documents.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    /**
     * Only the known field names are read; anything else in the query string is ignored.
     *
     * @return array<string, string|null>
     */
    private function validatedOverrides(Request $request): array
    {
        $rules = [];

        foreach (array_keys(IrdDocumentRegistry::FIELDS) as $key) {
            $rules[IrdDocumentRegistry::inputName($key)] = ['nullable', 'string', 'max:'.IrdDocumentRegistry::MAX_FIELD_LENGTH];
        }

        return $request->validate($rules);
    }
}
