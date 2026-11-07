<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Models\BillingMeter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class BillingMeterService
{
    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $data  validated create params */
    public function create(array $data): BillingMeter
    {
        $taken = fn () => new BillingException(
            "A meter with event_name ':eventName' already exists.",
            param: 'event_name',
            errorCode: 'resource_already_exists',
            replace: ['eventName' => $data['event_name']],
        );

        if (BillingMeter::query()->where('event_name', $data['event_name'])->exists()) {
            throw $taken();
        }

        try {
            return DB::transaction(function () use ($data): BillingMeter {
                $meter = BillingMeter::create([
                    'display_name' => $data['display_name'],
                    'event_name' => $data['event_name'],
                    'aggregation' => $data['default_aggregation']['formula'],
                    'customer_key' => $data['customer_mapping']['event_payload_key'] ?? 'stripe_customer_id',
                    'value_key' => $data['value_settings']['event_payload_key'] ?? 'value',
                    'event_time_window' => $data['event_time_window'] ?? null,
                ]);

                $this->events->record('billing.meter.created', $meter->refresh());

                return $meter;
            });
        } catch (UniqueConstraintViolationException) {
            throw $taken();
        }
    }

    public function rename(BillingMeter $meter, string $displayName): BillingMeter
    {
        if ($meter->display_name !== $displayName) {
            $previous = ['display_name' => $meter->display_name];

            DB::transaction(function () use ($meter, $displayName, $previous): void {
                $meter->update(['display_name' => $displayName]);
                $this->events->record('billing.meter.updated', $meter, $previous);
            });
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

        DB::transaction(function () use ($meter, $status, $deactivatedAt, $event, $previous): void {
            $meter->update(['status' => $status, 'deactivated_at' => $deactivatedAt]);
            $this->events->record($event, $meter, $previous);
        });

        return $meter;
    }
}
