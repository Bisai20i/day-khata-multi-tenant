<?php

namespace App\Enums;

/**
 * Where a tenant stands against its trial or license dates. Depends on today,
 * so never stored (see App\Support\Subscription\Subscription::state()), and
 * separate from TenantStatus.
 */
enum SubscriptionState: string
{
    case Active = 'active';
    case Grace = 'grace';
    case Expired = 'expired';
}
