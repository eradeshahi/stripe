<?php

declare(strict_types=1);

namespace App\Support\Enums;

enum EventType: string
{
    case SubscriptionCreated = 'subscription.created';
    case SubscriptionUpdated = 'subscription.updated';
    case SubscriptionCanceled = 'subscription.canceled';
    case SubscriptionPaused = 'subscription.paused';
    case SubscriptionResumed = 'subscription.resumed';
    case TrialStarted = 'subscription.trial_started';
    case TrialEnded = 'subscription.trial_ended';
    case InvoiceGenerated = 'invoice.generated';
    case InvoicePaid = 'invoice.paid';
    case InvoiceFailed = 'invoice.failed';
    case WebhookRetried = 'webhook.retried';
}

