<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Events\Subscription\SubscriptionCanceled;
use App\Events\Subscription\SubscriptionCreated;
use App\Events\Subscription\SubscriptionUpdated;
use App\Events\Subscription\TrialEnded;
use App\Events\Subscription\TrialStarted;
use App\Models\DiscountValidation;
use App\Models\Subscription;
use App\Repositories\Contracts\SubscriptionRepositoryInterface;
use App\Services\Integrations\DiscountClient;
use App\Services\Logging\AuditLogger;
use App\Support\DTOs\SubscriptionData;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SubscriptionService
{
    public function __construct(
        private readonly SubscriptionRepositoryInterface $subscriptions,
        private readonly InvoiceService $invoices,
        private readonly DiscountClient $discounts,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function create(SubscriptionData $data): Subscription
    {
        return DB::transaction(function () use ($data): Subscription {
            $subscription = $this->subscriptions->create($data)->load(['customer', 'plan', 'items']);

            $this->syncItems($subscription, $data->items());

            $this->handleDiscount($subscription, $data);

            $this->auditLogger->logSubscriptionCreated($subscription, $data->actor());

            event(new SubscriptionCreated($subscription));

            if ($subscription->trial_ends_at) {
                event(new TrialStarted($subscription));
            }

            if ($data->shouldGenerateInvoiceImmediately()) {
                $invoice = $this->invoices->generateForSubscription($subscription);
                $subscription->setRelation('latestInvoice', $invoice);
            }

            return $subscription->refresh()->load(['plan', 'items']);
        });
    }

    public function update(Subscription $subscription, SubscriptionData $data): Subscription
    {
        return DB::transaction(function () use ($subscription, $data): Subscription {
            $subscription = $this->subscriptions->update($subscription, $data)->load(['customer', 'plan', 'items']);

            $this->syncItems($subscription, $data->items());

            $this->handleDiscount($subscription, $data);

            $this->auditLogger->logSubscriptionUpdated($subscription, $data->actor());

            event(new SubscriptionUpdated($subscription));

            if ($subscription->trial_ends_at && $subscription->trial_ends_at->isPast()) {
                event(new TrialEnded($subscription));
            }

            return $subscription->refresh()->load(['plan', 'items']);
        });
    }

    public function cancel(Subscription $subscription, bool $cancelAtPeriodEnd = false): Subscription
    {
        $subscription->fill([
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'status' => $cancelAtPeriodEnd ? $subscription->status : 'canceled',
        ]);

        if (! $cancelAtPeriodEnd) {
            $subscription->ends_at = now();
        }

        $subscription->save();

        $this->auditLogger->logSubscriptionCanceled($subscription);

        event(new SubscriptionCanceled($subscription));

        return $subscription->refresh()->load(['plan', 'items']);
    }

    public function pause(Subscription $subscription): Subscription
    {
        $subscription->update([
            'status' => 'paused',
        ]);

        $this->auditLogger->logSubscriptionPaused($subscription);

        return $subscription->refresh()->load(['plan', 'items']);
    }

    public function resume(Subscription $subscription): Subscription
    {
        $subscription->update([
            'status' => 'active',
        ]);

        $this->auditLogger->logSubscriptionResumed($subscription);

        return $subscription->refresh();
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function syncItems(Subscription $subscription, array $items): void
    {
        $subscription->items()->delete();

        foreach ($items as $item) {
            $subscription->items()->create([
                'plan_feature_id' => Arr::get($item, 'plan_feature_id'),
                'addon_code' => Arr::get($item, 'addon_code'),
                'quantity' => (int) Arr::get($item, 'quantity', 1),
                'unit_amount_cents' => Arr::get($item, 'unit_amount_cents'),
                'usage_type' => Arr::get($item, 'usage_type', 'licensed'),
            ]);
        }

        $subscription->load('items');
    }

    private function handleDiscount(Subscription $subscription, SubscriptionData $data): void
    {
        $code = $data->discountCode();

        if (! $code) {
            return;
        }

        try {
            $response = $this->discounts->validate(
                $code,
                $subscription->customer->customer_code,
                $subscription->plan->code,
            );

            DiscountValidation::query()->create([
                'subscription_id' => $subscription->id,
                'discount_code' => $response->discountCode(),
                'response_payload' => $response->payload(),
                'is_valid' => $response->isValid(),
                'discount_amount_cents' => $response->amountCents(),
                'discount_percentage' => $response->percentage(),
                'validated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Discount validation failed', [
                'subscription_id' => $subscription->id,
                'code' => $code,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }
}

