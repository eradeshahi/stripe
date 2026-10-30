<?php

namespace App\Billing\Enums;

enum SubscriptionStatus: string
{
    case Incomplete = 'incomplete';
    case IncompleteExpired = 'incomplete_expired';
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Unpaid = 'unpaid';
    case Canceled = 'canceled';
    case Paused = 'paused';

    /**
     * Statuses for which the billing engine keeps rolling periods forward.
     *
     * @return list<self>
     */
    public static function billable(): array
    {
        return [self::Trialing, self::Active, self::PastDue, self::Unpaid];
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Canceled, self::IncompleteExpired], true);
    }
}
