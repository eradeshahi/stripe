<?php

namespace App\Billing\Services;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\BillingContext;
use App\Models\ActiveEntitlement;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookDeliveryAttempt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Audit trail of dashboard mutations. While a dashboard request is active (DashboardContext calls begin()),
 * every tenant-owned model that is created, updated or deleted is recorded automatically; services can call
 * record() for semantic actions such as "api_key.rolled".
 */
final class AuditLogger
{
    /** Derived or system-written rows; the user's own action is already recorded on the parent object. */
    private const IGNORED = [
        AuditLog::class, ApiKey::class, Event::class, IdempotencyKey::class, WebhookDelivery::class,
        WebhookDeliveryAttempt::class, ActiveEntitlement::class,
    ];

    private const SENSITIVE = ['secret', 'password', 'token', 'hash', 'provider_reference', 'credentials'];

    private ?User $user = null;

    private ?string $ip = null;

    private bool $paused = false;

    private int $muted = 0;

    public function begin(User $user, ?string $ip): void
    {
        $this->user = $user;
        $this->ip = $ip;
    }

    public function end(): void
    {
        $this->user = null;
        $this->ip = null;
    }

    /**
     * Runs the callback without writing any audit row, automatic or explicit: for an action whose caller records
     * one more specific row itself.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function muted(callable $callback): mixed
    {
        $this->muted++;

        try {
            return $callback();
        } finally {
            $this->muted--;
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, Model|string|null $object = null, ?array $before = null, ?array $after = null): ?AuditLog
    {
        $user = $this->user ?? Auth::user();

        if ($this->muted > 0 || ! $user instanceof User || ! app(BillingContext::class)->active()) {
            return null;
        }

        [$type, $id] = $object instanceof Model
            ? [Str::snake(class_basename($object)), (string) $object->getKey()]
            : [null, $object];

        $this->paused = true;

        try {
            return AuditLog::create([
                'user_id' => $user->getKey(),
                'user_email' => $user->email,
                'action' => $action,
                'object_type' => $type,
                'object_id' => $id,
                'before' => $before,
                'after' => $after,
                'ip' => $this->ip,
            ]);
        } finally {
            $this->paused = false;
        }
    }

    /** Records an action made with an API key (no dashboard user). The key prefix stands in for the actor. */
    public function recordApi(string $action, Model $object, ?array $before = null, ?array $after = null): ?AuditLog
    {
        $context = app(BillingContext::class);
        $key = $context->apiKey();

        if ($this->muted > 0 || $this->user !== null || Auth::user() instanceof User || $key === null || ! $context->active()) {
            return null;
        }

        $request = app()->bound('request') ? app('request') : null;
        $this->paused = true;

        try {
            return AuditLog::create([
                'user_email' => 'api_key:'.$key->prefix,
                'action' => $action,
                'object_type' => Str::snake(class_basename($object)),
                'object_id' => (string) $object->getKey(),
                'before' => $before,
                'after' => ($after ?? []) + ['api_key_id' => $key->getKey(), 'request_id' => $request?->attributes->get('billing.request_id')],
                'ip' => $request?->ip(),
            ]);
        } finally {
            $this->paused = false;
        }
    }

    /**
     * Records an action made by a customer inside the portal; the actor is "portal:<customer_id>".
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function recordPortal(string $customerId, string $action, Model $object, ?array $before = null, ?array $after = null, ?string $ip = null): ?AuditLog
    {
        if ($this->muted > 0 || ! app(BillingContext::class)->active()) {
            return null;
        }

        $this->paused = true;

        try {
            return AuditLog::create([
                'user_email' => 'portal:'.$customerId,
                'action' => $action,
                'object_type' => Str::snake(class_basename($object)),
                'object_id' => (string) $object->getKey(),
                'before' => $before,
                'after' => $after,
                'ip' => $ip,
            ]);
        } finally {
            $this->paused = false;
        }
    }

    public function capture(string $operation, Model $model): void
    {
        if ($this->user === null || $this->paused || $this->muted > 0 || in_array($model::class, self::IGNORED, true)
            || ! app(BillingContext::class)->active() || ! in_array(BelongsToAccount::class, class_uses_recursive($model), true)) {
            return;
        }

        $before = $after = null;

        if ($operation === 'created') {
            $after = $this->clean($model->getAttributes());
        } elseif ($operation === 'deleted') {
            $before = $this->clean($model->getAttributes());
        } else {
            $changed = array_keys($model->getChanges());
            $changed = array_diff($changed, ['updated_at']);

            if ($changed === []) {
                return;
            }

            $before = $this->clean(array_intersect_key($model->getRawOriginal(), array_flip($changed)));
            $after = $this->clean(array_intersect_key($model->getAttributes(), array_flip($changed)));
        }

        $this->record(Str::snake(class_basename($model)).'.'.$operation, $model, $before, $after);
    }

    /** @param  array<string, mixed>  $attributes */
    private function clean(array $attributes): array
    {
        return array_filter(
            $attributes,
            fn ($value, string $key) => ! Str::contains($key, self::SENSITIVE),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
