<?php

declare(strict_types=1);

namespace App\Services\Logging;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Subscription;

final class AuditLogger
{
    public function logSubscriptionCreated(Subscription $subscription, ?string $actorId): void
    {
        $this->log('subscription.created', $subscription, $actorId, null, $subscription->toArray());
    }

    public function logSubscriptionUpdated(Subscription $subscription, ?string $actorId): void
    {
        $this->log('subscription.updated', $subscription, $actorId, $subscription->getOriginal(), $subscription->getAttributes());
    }

    public function logSubscriptionCanceled(Subscription $subscription): void
    {
        $this->log('subscription.canceled', $subscription, null, null, $subscription->getAttributes());
    }

    public function logSubscriptionPaused(Subscription $subscription): void
    {
        $this->log('subscription.paused', $subscription, null, null, $subscription->getAttributes());
    }

    public function logSubscriptionResumed(Subscription $subscription): void
    {
        $this->log('subscription.resumed', $subscription, null, null, $subscription->getAttributes());
    }

    public function logInvoiceGenerated(Invoice $invoice): void
    {
        $this->log('invoice.generated', $invoice, null, null, $invoice->toArray());
    }

    public function logInvoicePaid(Invoice $invoice): void
    {
        $this->log('invoice.paid', $invoice, null, null, $invoice->toArray());
    }

    public function logInvoiceFailed(Invoice $invoice): void
    {
        $this->log('invoice.failed', $invoice, null, null, $invoice->toArray());
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function log(string $action, object $entity, ?string $actorId, ?array $before, ?array $after): void
    {
        AuditLog::query()->create([
            'actor_type' => $actorId ? 'user' : 'system',
            'actor_id' => $actorId,
            'action' => $action,
            'entity_type' => $entity::class,
            'entity_id' => method_exists($entity, 'getKey') ? $entity->getKey() : null,
            'before_state' => $before,
            'after_state' => $after,
            'context' => [
                'request_id' => request()?->headers->get('X-Request-Id'),
            ],
        ]);
    }
}

