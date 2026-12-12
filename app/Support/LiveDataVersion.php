<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * A cheap per-tenant "data version" token. Every successful write request
 * rotates it (see App\Http\Middleware\BumpLiveDataVersion); open browser tabs
 * poll one tiny endpoint and only do a full Inertia reload when the token
 * changed.
 *
 * The token lives in the default cache store. In a web request that store is
 * built before tenancy starts (AbortIfTenantSuspended resolves it ahead of
 * InitializeTenancyByDomain), so with the `database` store it is the CENTRAL
 * database's `cache` table, not the tenant's. That is why the key embeds the
 * tenant id: it alone keeps tenants apart. A cache problem must never break a
 * page or a save, so every failure is swallowed here.
 */
final class LiveDataVersion
{
    /**
     * The current token, or null when there is no tenant context or the cache
     * could not be read. A tenant that has never been written to reports '0'.
     */
    public static function current(): ?string
    {
        if (! self::tenancyInitialized()) {
            return null;
        }

        try {
            return (string) Cache::get(self::key(), '0');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Rotate the token. No-op outside a tenant context; cache failures are
     * reported and swallowed so they can never break the save that triggered it.
     */
    public static function bump(): void
    {
        if (! self::tenancyInitialized()) {
            return;
        }

        try {
            Cache::forever(self::key(), (string) Str::uuid());
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function tenancyInitialized(): bool
    {
        return tenancy()->initialized === true && tenancy()->tenant !== null;
    }

    private static function key(): string
    {
        return 'live-data-version:'.tenant('id');
    }
}
