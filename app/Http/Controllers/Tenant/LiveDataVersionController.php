<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Support\LiveDataVersion;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;

/**
 * The tiny endpoint open browser tabs poll to learn whether the tenant's data
 * changed. Returns only the current version token (one cache-store read, no
 * Inertia page) and is marked non-cacheable so no domain, CDN or proxy can
 * serve a stale token.
 */
class LiveDataVersionController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()
            ->json([
                'version' => LiveDataVersion::current(),
                // The deployed build: tabs on an older build never reload in the
                // background (Inertia would hard-reload the browser and wipe forms).
                'asset' => Inertia::getVersion(),
            ])
            ->header('Cache-Control', 'no-store, private');
    }
}
