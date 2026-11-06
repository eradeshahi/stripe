<?php

namespace Tests\Feature\Credits;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Services\BillingEngine;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;

/** A sum meter priced at 10 per unit, optionally next to a licensed item of 2000, for the credits and thresholds tests. */
trait MeteredSetup
{
    private ?BillingMeter $meter = null;

    private function meter(): BillingMeter
    {
        return $this->meter ??= BillingMeter::create(['display_name' => 'API calls', 'event_name' => 'api_calls', 'aggregation' => 'sum']);
    }

    /** @param  array<string, mixed>  $options */
    private function meteredSubscription(Customer $customer, bool $withLicensed = false, array $options = []): Subscription
    {
        $items = [['price' => $this->makePrice(['usage_type' => 'metered', 'meter_id' => $this->meter()->id, 'unit_amount' => 10])->id]];

        if ($withLicensed) {
            $items[] = ['price' => $this->makePrice(['unit_amount' => 2000])->id, 'quantity' => 1];
        }

        $subscription = $this->makeSubscription($customer, $items, $options);

        // An unpaid first invoice would put the renewal into dunning, which is not what these tests are about.
        $withLicensed && $this->postJson("/v1/invoices/{$subscription->latest_invoice_id}/pay", ['paid_out_of_band' => true], $this->apiHeaders())->assertOk();

        return $subscription;
    }

    private function sendUsage(Customer $customer, int $value): void
    {
        $this->postJson('/v1/billing/meter_events', [
            'event_name' => $this->meter()->event_name,
            'payload' => ['stripe_customer_id' => $customer->id, 'value' => (string) $value],
        ], $this->apiHeaders())->assertOk();
    }

    /** Runs the renewal at period end, waits out the hour late meter events get, and returns the renewal invoice. */
    private function renew(Subscription $subscription): Invoice
    {
        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $this->travel(2)->hours();
        app(BillingEngine::class)->run();

        return Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')
            ->where('status', '!=', InvoiceStatus::Draft)->sole();
    }

    /** @param  array<string, mixed>  $body */
    private function grant(Customer $customer, int $value, array $body = []): array
    {
        return $this->postJson('/v1/billing/credit_grants', $body + [
            'customer' => $customer->id,
            'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'usd', 'value' => $value]],
            'applicability_config' => ['scope' => ['price_type' => 'metered']],
            'category' => 'promotional',
        ], $this->apiHeaders())->assertOk()->json();
    }
}
