<?php

namespace Tests\Feature\Usage;

use App\Billing\Services\BillingEngine;
use App\Models\BillingMeter;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Event;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use App\Models\UsageCorrection;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class UsageCorrectionsTest extends TestCase
{
    private CarbonImmutable $start;

    private BillingMeter $meter;

    private Customer $customer;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = CarbonImmutable::parse('2027-01-01 00:00:00');
        $this->travelTo($this->start);

        $this->meter = BillingMeter::create(['display_name' => 'API calls', 'event_name' => 'api_calls', 'aggregation' => 'sum']);
        $this->customer = $this->makeCustomer();
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $this->meter->id, 'unit_amount' => 10]);
        $this->subscription = $this->makeSubscription($this->customer, [['price' => $price->id]]);

        $this->travelTo($this->start->addDays(5));
        $this->send(100, 'early');

        // Renewal at the period end, finalized after the hour a metered renewal waits for late events.
        $this->travelTo($this->start->addMonth()->addMinute());
        app(BillingEngine::class)->run();
        $this->travelTo($this->start->addMonth()->addMinutes(70));
        app(BillingEngine::class)->run();
    }

    private function send(int $value, string $identifier, ?CarbonImmutable $at = null): void
    {
        $this->postJson('/v1/billing/meter_events', array_filter([
            'event_name' => 'api_calls',
            'identifier' => $identifier,
            'payload' => ['stripe_customer_id' => $this->customer->id, 'value' => (string) $value],
            'timestamp' => $at?->getTimestamp(),
        ]), $this->apiHeaders())->assertOk();
    }

    public function test_usage_that_arrives_after_finalization_is_billed_on_the_next_invoice_and_a_cancellation_credits_it(): void
    {
        $this->travelTo($this->start->addMonth()->addHours(3));
        $this->send(30, 'late', $this->start->addMonth()->subDay());
        $this->artisan('billing:usage:reconcile')->assertSuccessful();

        $correction = UsageCorrection::query()->sole();
        $this->assertSame([100, 130, 300, UsageCorrection::INVOICED], [$correction->quantity_before, $correction->quantity_after, $correction->amount, $correction->status]);
        $item = InvoiceItem::query()->findOrFail($correction->invoice_item_id);
        $this->assertSame([300, null, $this->subscription->id], [$item->amount, $item->invoice_id, $item->subscription_id]);
        $this->assertSame(1, Event::query()->where('type', 'billing.usage_correction.created')->count());

        // Recounting again finds nothing new: a line is corrected once per change.
        $this->artisan('billing:usage:reconcile')->assertSuccessful();
        $this->assertSame(1, UsageCorrection::query()->count());

        $this->travelTo($this->start->addMonth()->addHours(5));
        $this->postJson('/v1/billing/meter_event_adjustments', [
            'event_name' => 'api_calls', 'type' => 'cancel', 'cancel' => ['identifier' => 'late'],
        ], $this->apiHeaders())->assertOk();
        $this->artisan('billing:usage:reconcile')->assertSuccessful();

        $credit = UsageCorrection::query()->latest('created_at')->latest('id')->first();
        $this->assertSame([130, 100, -300], [$credit->quantity_before, $credit->quantity_after, $credit->amount]);
        $this->assertSame(0, (int) InvoiceItem::query()->whereNull('invoice_id')->sum('amount'));

        $this->getJson("/v1/billing/usage_corrections?customer={$this->customer->id}", $this->apiHeaders())->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.object', 'billing.usage_correction');
        $this->getJson('/v1/billing/usage_corrections', $this->restrictedHeaders(['customers' => 'read']))->assertForbidden();
    }

    public function test_with_late_usage_set_to_record_the_difference_is_recorded_and_announced_but_not_billed(): void
    {
        $this->postJson('/v1/billing_settings', ['late_usage' => 'record'], $this->apiHeaders())->assertOk()->assertJsonPath('late_usage', 'record');
        $this->assertSame(BillingSettings::LATE_USAGE_RECORD, $this->inMode(false, fn () => BillingSettings::current()->lateUsage()));

        $this->travelTo($this->start->addMonth()->addHours(3));
        $this->send(30, 'late', $this->start->addMonth()->subDay());
        $this->artisan('billing:usage:reconcile')->assertSuccessful();

        $correction = UsageCorrection::query()->sole();
        $this->assertSame([UsageCorrection::RECORDED, null, 300], [$correction->status, $correction->invoice_item_id, $correction->amount]);
        $this->assertSame(0, InvoiceItem::query()->whereNull('invoice_id')->count());
        $this->assertSame(1, Event::query()->where('type', 'billing.usage_correction.created')->count());
    }

    public function test_usage_of_a_later_period_does_not_touch_an_earlier_invoice(): void
    {
        $this->travelTo($this->start->addMonth()->addHours(3));
        $this->send(30, 'next-period');
        $this->artisan('billing:usage:reconcile')->assertSuccessful();

        $this->assertSame(0, UsageCorrection::query()->count());
    }
}
