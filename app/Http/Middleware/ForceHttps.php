<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirects plain-HTTP web requests to HTTPS when `app.force_https`
 * (FORCE_HTTPS_REDIRECT) is on (IRD #20). Opt-in, so local dev and tests are
 * untouched.
 *
 * Behind a reverse proxy this only works once trusted proxies are configured
 * (TRUSTED_PROXIES in bootstrap/app.php): otherwise every request looks like
 * HTTP and the redirect loops.
 */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.force_https') && ! $request->secure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
