<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\LiveDataVersion;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rotates the tenant's live-data version token after any successful write
 * request, so other open tabs notice the change and reload.
 *
 * Bumps before the response leaves (not in terminate()), so the redirect GET
 * that follows a save already renders the fresh token and the saving tab does
 * not mistake its own write for someone else's. A request counts as a write
 * when its method is not GET/HEAD/OPTIONS and the response status is below 400
 * (redirects count; validation 422 and other errors do not).
 *
 * Limitation: writes made outside HTTP requests (queue jobs, artisan commands,
 * webhooks) do not bump the token. Those changes are picked up by the page's
 * next normal navigation.
 */
class BumpLiveDataVersion
{
    /** Request attribute holding the token as it was before the controller ran. */
    public const SNAPSHOT_ATTRIBUTE = 'live_data_version';

    /**
     * Routes that only compute a preview (nothing is stored) and so must not
     * make every open tab reload. Matched on the route name's last segment.
     */
    private const PREVIEW_ROUTE_SUFFIXES = ['.estimate', '.preview'];

    public function handle(Request $request, Closure $next): Response
    {
        // Page loads: capture the token before the controller reads its data.
        // The poll itself (JSON) reads the latest value on its own.
        if ($request->isMethodSafe() && ! $request->expectsJson()) {
            $request->attributes->set(self::SNAPSHOT_ATTRIBUTE, LiveDataVersion::current());
        }

        $response = $next($request);

        if (! $request->isMethodSafe() && ! $request->isMethod('OPTIONS') && $response->getStatusCode() < 400 && ! $this->failedValidation($request, $response) && ! $this->isPreviewRoute($request)) {
            LiveDataVersion::bump();
        }

        return $response;
    }

    private function isPreviewRoute(Request $request): bool
    {
        $name = (string) $request->route()?->getName();

        foreach (self::PREVIEW_ROUTE_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A failed form comes back as a redirect with the errors flashed to the
     * session, not as a 4xx, and nothing was written.
     */
    private function failedValidation(Request $request, Response $response): bool
    {
        if (! $response->isRedirection() || ! $request->hasSession()) {
            return false;
        }

        $errors = $request->session()->get('errors');

        return $errors instanceof ViewErrorBag && $errors->any();
    }
}
