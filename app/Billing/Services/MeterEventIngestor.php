<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Clock;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\MeterEvent;
use App\Models\MeterEventError;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MeterEventIngestor
{
    private const MAX_AGE_DAYS = 35;

    private const MAX_FUTURE_MINUTES = 5;

    private const MAX_VALUE = '1000000000000000';

    private const CANCEL_WINDOW_HOURS = 24;

    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  array{event_name: string, payload: array<string, string|null>, identifier?: string|null, timestamp?: int|null}  $input
     */
    public function ingest(array $input): MeterEvent
    {
        $name = $input['event_name'];
        $identifier = $input['identifier'] ?? null;
        $meter = BillingMeter::query()->where('event_name', $name)->first();

        if (! $meter) {
            $this->reject(null, $input, 'resource_missing', "No billing meter exists for event_name ':name'.", 'event_name', ['name' => $name]);
        }

        // Retried identifiers are absorbed before anything else, even if the meter was deactivated since.
        if ($identifier !== null && $existing = $this->find($meter, $identifier)) {
            return $existing;
        }

        $identifier ??= (string) Str::uuid();

        if (! $meter->isActive()) {
            $this->reject($meter, $input, 'archived_meter', 'This billing meter is inactive and no longer accepts events.', 'event_name');
        }

        // A test clock customer's events are stamped and bounded in the clock's time, like its usage records.
        $customerId = $input['payload'][$meter->customer_key] ?? null;

        return $this->clock->forCustomer(is_string($customerId) ? $customerId : null, function () use ($meter, $identifier, $input): MeterEvent {
            $event = $this->record($meter, $identifier, $input);
            app(BillingThresholdService::class)->afterUsage($event->customer_id);

            return $event;
        });
    }

    /**
     * @param  array{event_name: string, payload: array<string, string|null>, identifier?: string|null, timestamp?: int|null}  $input
     */
    private function record(BillingMeter $meter, string $identifier, array $input): MeterEvent
    {
        $name = $input['event_name'];
        $timestamp = isset($input['timestamp']) ? CarbonImmutable::createFromTimestampUTC($input['timestamp']) : CarbonImmutable::now();

        if ($timestamp->lessThan(now()->subDays(self::MAX_AGE_DAYS))) {
            $this->reject($meter, $input, 'timestamp_too_far_in_past', 'The timestamp is more than 35 days in the past.', 'timestamp');
        }

        if ($timestamp->greaterThan(now()->addMinutes(self::MAX_FUTURE_MINUTES))) {
            $this->reject($meter, $input, 'timestamp_in_future', 'The timestamp is more than 5 minutes in the future.', 'timestamp');
        }

        $customerId = $input['payload'][$meter->customer_key] ?? null;

        if ($customerId === null || $customerId === '') {
            $this->reject($meter, $input, 'meter_event_no_customer_defined', "The payload is missing ':key'.", 'payload', ['key' => $meter->customer_key]);
        }

        if (! Customer::query()->whereKey($customerId)->exists()) {
            $this->reject($meter, $input, 'meter_event_customer_not_found', "No such customer: ':id'.", 'payload', ['id' => $customerId]);
        }

        $value = $this->value($meter, $input);
        $bucket = $this->bucketStart($meter, $timestamp);

        try {
            return DB::transaction(function () use ($meter, $name, $identifier, $input, $customerId, $value, $timestamp, $bucket) {
                // Pre-aggregated meters keep only the latest event per customer per window.
                if ($bucket) {
                    // One writer per customer: two events of one window arriving together would both stay active.
                    Customer::query()->whereKey($customerId)->lockForUpdate()->first();

                    MeterEvent::query()
                        ->where('billing_meter_id', $meter->id)
                        ->where('customer_id', $customerId)
                        ->where('bucket_start', $bucket)
                        ->whereNull('cancelled_at')
                        ->update(['cancelled_at' => now()]);
                }

                return MeterEvent::create([
                    'billing_meter_id' => $meter->id,
                    'customer_id' => $customerId,
                    'event_name' => $name,
                    'identifier' => $identifier,
                    'value' => $value,
                    'payload' => $input['payload'],
                    'timestamp' => $timestamp,
                    'bucket_start' => $bucket,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->find($meter, $identifier) ?? throw BillingException::state('Concurrent meter event with the same identifier.');
        }
    }

    /** Only events received in the last 24 hours can be cancelled; cancelling twice is a no-op. */
    public function cancel(string $eventName, string $identifier): void
    {
        $meter = BillingMeter::query()->where('event_name', $eventName)->first()
            ?? throw BillingException::noSuch("No billing meter exists for event_name ':eventName'.", 'event_name', replace: ['eventName' => $eventName]);

        $event = $this->find($meter, $identifier)
            ?? throw BillingException::noSuch("No such meter event: ':identifier'.", 'cancel[identifier]', replace: ['identifier' => $identifier]);

        $this->clock->forCustomer($event->customer_id, function () use ($event): void {
            if ($event->created_at->lessThan(now()->subHours(self::CANCEL_WINDOW_HOURS))) {
                throw new BillingException('Only events received within the last 24 hours can be cancelled.', param: 'cancel[identifier]', errorCode: 'meter_event_adjustment_expired');
            }

            if ($event->cancelled_at === null) {
                $event->update(['cancelled_at' => now()]);
            }
        });
    }

    private function find(BillingMeter $meter, string $identifier): ?MeterEvent
    {
        return MeterEvent::query()->where('billing_meter_id', $meter->id)->where('identifier', $identifier)->first();
    }

    /** @param  array<string, mixed>  $input */
    private function value(BillingMeter $meter, array $input): string
    {
        $raw = $input['payload'][$meter->value_key] ?? null;

        if ($meter->aggregation === 'count') {
            return is_string($raw) && preg_match('/^-?\d+(\.\d+)?$/', $raw) ? $this->clamp($raw) : '0';
        }

        if ($raw === null || $raw === '') {
            $this->reject($meter, $input, 'meter_event_value_not_found', "The payload is missing ':key'.", 'payload', ['key' => $meter->value_key]);
        }

        if (! preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            $this->reject($meter, $input, 'meter_event_invalid_value', "The ':key' value must be a number.", 'payload', ['key' => $meter->value_key]);
        }

        return $this->clamp($raw);
    }

    private function clamp(string $value): string
    {
        $value = bcadd($value, '0', 8);

        if (bccomp(ltrim($value, '-'), self::MAX_VALUE, 8) > 0) {
            return str_starts_with($value, '-') ? '-'.self::MAX_VALUE : self::MAX_VALUE;
        }

        return $value;
    }

    private function bucketStart(BillingMeter $meter, CarbonImmutable $timestamp): ?CarbonImmutable
    {
        return match ($meter->event_time_window) {
            'hour' => $timestamp->startOfHour(),
            'day' => $timestamp->startOfDay(),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $input */
    private function reject(?BillingMeter $meter, array $input, string $code, string $message, ?string $param, array $replace = []): never
    {
        $exception = new BillingException($message, param: $param, errorCode: $code, replace: $replace);

        MeterEventError::create([
            'billing_meter_id' => $meter?->id,
            'event_name' => $input['event_name'],
            'identifier' => $input['identifier'] ?? null,
            'code' => $code,
            'message' => $exception->getMessage(),
        ]);

        throw $exception;
    }
}
