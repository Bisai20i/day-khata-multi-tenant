<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Central-wide platform configuration (mail, branding, trial/grace-period
 * defaults). A singleton - there should only ever be exactly one row.
 * Always resolve it via current(), never PlatformSetting::find()/query()
 * directly, so a fresh install still gets a usable default row on first
 * access. Mirrors CompanySetting's tenant-side singleton pattern.
 *
 * Pinned to the central connection: it is also read during tenant requests,
 * where the default connection is the tenant's database.
 */
#[Fillable([
    'mail_mailer', 'mail_host', 'mail_port', 'mail_username', 'mail_password', 'mail_encryption',
    'mail_from_address', 'mail_from_name', 'platform_name', 'support_email',
    'default_trial_days', 'default_grace_period_days',
])]
class PlatformSetting extends Model
{
    use CentralConnection;

    /** Matches the column default in the platform_settings migration. */
    private const DEFAULT_GRACE_PERIOD_DAYS = 30;

    /**
     * Every tenant stores its own grace end, so a change to the default grace
     * days is written through to them.
     */
    protected static function booted(): void
    {
        static::saved(function (PlatformSetting $settings): void {
            $createdWithGraceDays = $settings->wasRecentlyCreated && $settings->default_grace_period_days !== null;

            if ($createdWithGraceDays || $settings->wasChanged('default_grace_period_days')) {
                Tenant::recalculateSubscriptionDates();
            }
        });
    }

    /**
     * The default grace days, read without creating the settings row.
     */
    public static function graceDays(): int
    {
        return (int) (static::query()->value('default_grace_period_days') ?? self::DEFAULT_GRACE_PERIOD_DAYS);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mail_password' => 'encrypted',
            'default_trial_days' => 'integer',
            'default_grace_period_days' => 'integer',
        ];
    }

    /**
     * firstOrCreate([]) on the create path never assigns default_trial_days/
     * default_grace_period_days on the model itself (fill([]) sets nothing),
     * so those columns are absent from the in-memory instance even though
     * the DB row gets its column defaults applied on insert - a bare
     * ->default_grace_period_days read on that exact instance returns null,
     * not 30. wasRecentlyCreated is only true on that one path, so this only
     * pays for an extra query on a fresh install's very first call, not on
     * every call.
     */
    public static function current(): self
    {
        $settings = static::firstOrCreate([]);

        return $settings->wasRecentlyCreated ? $settings->fresh() : $settings;
    }
}
