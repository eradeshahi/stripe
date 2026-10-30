<?php

declare(strict_types=1);

namespace App\Support\Enums;

enum SubscriptionStatus: string
{
    case Pending = 'pending';
    case Trialing = 'trialing';
    case Active = 'active';
    case Paused = 'paused';
    case PastDue = 'past_due';
    case Canceled = 'canceled';
}

