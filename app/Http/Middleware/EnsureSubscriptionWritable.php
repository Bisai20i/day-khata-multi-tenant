<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a tenant whose subscription has expired (access end plus grace both
 * passed) read-only: page loads, prints and exports keep working, every other
 * request is refused.
 */
class EnsureSubscriptionWritable
{
    /**
     * Writes an expired tenant may still make: leaving, securing the account,
     * taking its data with it, and the session-only branch switcher.
     */
    private const ALLOWED_ROUTES = [
        'tenant.logout',
        'tenant.profile.password',
        'tenant.backups.store',
        'tenant.active-branch.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->routeIs(...self::ALLOWED_ROUTES)) {
            return $next($request);
        }

        $tenant = tenant();

        if (! $tenant instanceof Tenant || ! $tenant->subscription()->isReadOnly()) {
            return $next($request);
        }

        $message = sprintf(
            'Your subscription has ended, so this account is read-only. Contact %s to renew.',
            PlatformSetting::current()->support_email ?: 'support',
        );

        // ajax() too: a fetch() that lists application/pdf first in Accept does
        // not "expect JSON", and would follow a redirect and take the returned
        // page for its file.
        if (! $request->header('X-Inertia') && ($request->expectsJson() || $request->ajax())) {
            return response()->json(['message' => $message], 403);
        }

        // Errors rather than a 403 page: the form stays open and reports the
        // failure, and BumpLiveDataVersion does not count it as a write.
        return redirect()->back()->withErrors(['subscription' => $message]);
    }
}
