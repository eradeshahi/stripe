<?php

namespace App\Billing\Services;

use App\Billing\Jobs\DeliverWebhook;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\EventCatalog;
use App\Models\Event;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Persists domain events (the /v1/events feed) and fans them out to webhook endpoints. Call it inside the
 * transaction of the change it describes: the event and its delivery rows commit together, the jobs are
 * only dispatched after commit.
 */
class EventRecorder
{
    /**
     * @param  array<string, mixed>  $previousAttributes
     */
    public function record(string $type, Model $object, array $previousAttributes = [], array $extra = []): Event
    {
        return $this->store(
            $type,
            (string) $object->getKey(),
            $object->toResource()->resolve() + $extra,
            $previousAttributes,
            (string) $object->getAttribute('account_id'),
            (bool) $object->getAttribute('livemode'),
            fn (string $accountId, bool $livemode) => $this->subscribers($accountId, $livemode, $type),
        );
    }

    /** An event for the active account and mode whose object is not a tenant model (account.updated). */
    public function recordSnapshot(string $type, string $objectId, array $snapshot, array $previousAttributes = []): Event
    {
        $context = app(BillingContext::class);

        return $this->store($type, $objectId, $snapshot, $previousAttributes, (string) $context->accountId(), $context->livemode(),
            fn (string $accountId, bool $livemode) => $this->subscribers($accountId, $livemode, $type));
    }

    /**
     * Sets top-level fields of an event recorded earlier in the same transaction (deliveries only read it after commit).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $previousAttributes
     */
    public function amend(Event $event, array $data, array $previousAttributes = []): void
    {
        $snapshot = json_decode($event->getRawOriginal('data'));
        $previous = json_decode($event->getRawOriginal('previous_attributes') ?? 'null') ?? new \stdClass;

        foreach ($data as $key => $value) {
            $snapshot->{$key} = $value;
        }

        foreach ($previousAttributes as $key => $value) {
            $previous->{$key} = $value;
        }

        $raw = ['data' => json_encode($snapshot), 'previous_attributes' => (array) $previous ? json_encode($previous) : null];
        Event::withoutGlobalScopes()->whereKey($event->id)->update($raw);
        $event->setRawAttributes($raw + $event->getAttributes(), true);
    }

    /** A synthetic event delivered only to one endpoint, whatever its enabled_events say. */
    public function recordTest(WebhookEndpoint $endpoint): Event
    {
        $id = 'test_'.strtolower((string) Str::ulid());

        return $this->store(
            EventCatalog::TEST_TYPE,
            $id,
            ['id' => $id, 'object' => 'test', 'message' => 'This is a test event from your billing platform.'],
            [],
            $endpoint->account_id,
            (bool) $endpoint->livemode,
            fn () => collect([$endpoint]),
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $previous
     * @param  callable(string, bool): Collection<int, WebhookEndpoint>  $recipients
     */
    private function store(string $type, string $objectId, array $snapshot, array $previous, string $accountId, bool $livemode, callable $recipients): Event
    {
        $endpoints = $recipients($accountId, $livemode);
        $request = app()->bound('request') ? app('request') : null;
        $requestId = $request?->attributes->get('billing.request_id');
        // Real time, like deliveries: retention, listing and resend windows must not depend on a test clock.
        $wall = app(Clock::class)->wall();

        $event = Event::create([
            'type' => $type,
            'object_id' => $objectId,
            'object_version' => $this->nextObjectVersion($objectId),
            'data' => $snapshot,
            'previous_attributes' => $previous ?: null,
            'account_id' => $accountId,
            'livemode' => $livemode,
            'api_version' => config('billing.api_version'),
            'request_id' => $requestId,
            'idempotency_key' => $requestId ? ($request->header('Idempotency-Key') ?: null) : null,
            'pending_webhooks' => $endpoints->count(),
            'created_at' => $wall,
            'updated_at' => $wall,
        ]);

        foreach ($endpoints as $endpoint) {
            $this->schedule($event, $endpoint, 'auto');
        }

        return $event;
    }

    /**
     * The object's counter, raised in the transaction of the change: the row lock it takes orders the events of one
     * object as their transactions commit, so a higher version is always the newer state. insertOrIgnore, not a caught
     * unique violation, because a failed statement aborts the surrounding PostgreSQL transaction.
     */
    private function nextObjectVersion(string $objectId): int
    {
        DB::table('event_object_versions')->insertOrIgnore(['object_id' => $objectId, 'version' => 0]);
        DB::table('event_object_versions')->where('object_id', $objectId)->increment('version');

        return (int) DB::table('event_object_versions')->where('object_id', $objectId)->value('version');
    }

    public function schedule(Event $event, WebhookEndpoint $endpoint, string $trigger): WebhookDelivery
    {
        // Delivery runs on real time even while a test clock pins now().
        $clock = app(Clock::class);
        $wall = $clock->wall();

        $delivery = WebhookDelivery::create([
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $event->id,
            'account_id' => $event->account_id,
            'livemode' => $event->livemode,
            'trigger' => $trigger,
            'dedupe_key' => $trigger === 'auto' ? "{$event->id}.{$endpoint->id}" : null,
            'next_attempt_at' => $wall,
            'created_at' => $wall,
        ]);

        $job = DeliverWebhook::dispatch($delivery->id)->afterCommit();
        $clock->pinned() && $job->delay($wall);

        return $delivery;
    }

    /** @return Collection<int, WebhookEndpoint> */
    private function subscribers(string $accountId, bool $livemode, string $type): Collection
    {
        // Unscoped on purpose: the explicit account + mode match is the isolation guarantee for delivery.
        return WebhookEndpoint::withoutGlobalScopes()
            ->where('account_id', $accountId)
            ->where('livemode', $livemode)
            ->where('status', 'enabled')
            ->get()
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->listensTo($type))
            ->values();
    }
}
