<?php

declare(strict_types=1);

namespace App\Support\Subscription;

use App\Enums\SubscriptionState;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * Every rule about a tenant's trial, license and grace dates.
 *
 * The two answers that matter - the last day of access and the last day of
 * grace - are calculated here when the tenant (or the default grace days) is
 * saved and stored on the tenant row, so lists and request checks only compare
 * dates. The state itself depends on today and is never stored.
 *
 * All dates are 'Y-m-d' strings in the app timezone and whole days, inclusive:
 * the access end and the grace end both still belong to their period.
 */
final readonly class Subscription
{
    public function __construct(
        public ?string $accessEndsOn,
        public ?string $graceEndsOn,
        public ?string $kind,
    ) {}

    /**
     * The subscription as stored on the tenant.
     */
    public static function of(Tenant $tenant): self
    {
        $accessEndsOn = $tenant->access_ends_on?->toDateString();

        return new self(
            $accessEndsOn,
            $tenant->grace_ends_on?->toDateString() ?? $accessEndsOn,
            match (true) {
                $accessEndsOn === null => null,
                $tenant->license_ends_at !== null => 'license',
                default => 'trial',
            },
        );
    }

    /**
     * The license end date if set, else the trial end date. Null means access
     * never ends.
     */
    public static function accessEndFor(Tenant $tenant): ?string
    {
        return ($tenant->license_ends_at ?? $tenant->trial_ends_at)?->toDateString();
    }

    /**
     * The last grace day from the platform-wide default alone, ignoring any
     * per-tenant extension.
     */
    public static function defaultGraceEnd(string $accessEndsOn, int $graceDays): string
    {
        $end = CarbonImmutable::parse($accessEndsOn)->addDays($graceDays);

        // A DATE column holds four-digit years only, and a later one would
        // also sort before today as a string.
        return $end->year > 9999 ? '9999-12-31' : $end->toDateString();
    }

    /**
     * The values to store on the tenant row. The grace end is the later of the
     * default grace end and the tenant's extension.
     *
     * @param  ?int  $graceDays  pass when calculating many tenants, to read the setting once
     * @return array{access_ends_on: ?string, grace_ends_on: ?string}
     */
    public static function storedDatesFor(Tenant $tenant, ?int $graceDays = null): array
    {
        $accessEndsOn = self::accessEndFor($tenant);

        if ($accessEndsOn === null) {
            return ['access_ends_on' => null, 'grace_ends_on' => null];
        }

        $defaultEnd = self::defaultGraceEnd($accessEndsOn, $graceDays ?? PlatformSetting::graceDays());

        return [
            'access_ends_on' => $accessEndsOn,
            'grace_ends_on' => max($defaultEnd, $tenant->grace_extended_until?->toDateString() ?? $defaultEnd),
        ];
    }

    /**
     * Independent of the tenant's status: suspension is separate and manual.
     */
    public function state(): SubscriptionState
    {
        $today = now()->toDateString();

        return match (true) {
            $this->accessEndsOn === null || $today <= $this->accessEndsOn => SubscriptionState::Active,
            $today <= $this->graceEndsOn => SubscriptionState::Grace,
            default => SubscriptionState::Expired,
        };
    }

    public function isReadOnly(): bool
    {
        return $this->state() === SubscriptionState::Expired;
    }

    /**
     * Days of grace remaining, counting today (the last grace day is 1). Zero
     * outside the grace period.
     */
    public function daysLeft(): int
    {
        if ($this->state() !== SubscriptionState::Grace) {
            return 0;
        }

        return (int) CarbonImmutable::today()->diffInDays(CarbonImmutable::parse($this->graceEndsOn)) + 1;
    }

    /**
     * @return array{state: string, kind: ?string, access_ends_on: ?string, grace_ends_on: ?string, days_left: int}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state()->value,
            'kind' => $this->kind,
            'access_ends_on' => $this->accessEndsOn,
            'grace_ends_on' => $this->graceEndsOn,
            'days_left' => $this->daysLeft(),
        ];
    }
}
