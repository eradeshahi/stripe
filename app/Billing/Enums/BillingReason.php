<?php

namespace App\Billing\Enums;

enum BillingReason: string
{
    case SubscriptionCreate = 'subscription_create';
    case SubscriptionCycle = 'subscription_cycle';
    case SubscriptionUpdate = 'subscription_update';
    case SubscriptionThreshold = 'subscription_threshold';
    case Manual = 'manual';
    case Upcoming = 'upcoming';
}
