<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Models\BillingMeter;
use Illuminate\Database\UniqueConstraintViolationException;

class BillingMeterService
{
    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $data  validated create params */
    public function create(array $data): BillingMeter
    {
        $taken = fn () => new BillingException(
            "A meter with event_name '{$data['event_name']}' already exists.",
            param: 'event_name',
            errorCode: 'resource_already_exists',
        );

        if (BillingMeter::query()->where('event_name', $data['event_name'])->exists()) {
            throw $taken();
        }

        try {
            $meter = BillingMeter::create([
                'display_name' => $data['display_name'],
                'event_name' => $data['event_name'],
                'aggregation' => $data['default_aggregation']['formula'],
                'customer_key' => $data['customer_mapping']['event_payload_key'] ?? 'stripe_customer_id',
                'value_key' => $data['value_settings']['event_payload_key'] ?? 'value',
                'event_time_window' => $data['event_time_window'] ?? null,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $taken();
        }

        $this->events->record('billing.meter.created', $meter->refresh());

        return $meter;
    }

    public function rename(BillingMeter $meter, string $displayName): BillingMeter
    {
        if ($meter->display_name !== $displayName) {
            $previous = ['display_name' => $meter->display_name];
            $meter->update(['display_name' => $displayName]);
            $this->events->record('billing.meter.updated', $meter, $previous);
        }

        return $meter;
    }

    public function deactivate(BillingMeter $meter): BillingMeter
    {
        return $this->transition($meter, 'inactive', now(), 'billing.meter.deactivated');
    }

    public function reactivate(BillingMeter $meter): BillingMeter
    {
        return $this->transition($meter, 'active', null, 'billing.meter.reactivated');
    }

    private function transition(BillingMeter $meter, string $status, mixed $deactivatedAt, string $event): BillingMeter
    {
        if ($meter->status === $status) {
            return $meter;
        }

        $previous = ['status' => $meter->status];
        $meter->update(['status' => $status, 'deactivated_at' => $deactivatedAt]);
        $this->events->record($event, $meter, $previous);

        return $meter;
    }
}
