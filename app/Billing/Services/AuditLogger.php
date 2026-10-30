<?php

namespace App\Billing\Services;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\BillingContext;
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
        WebhookDeliveryAttempt::class,
    ];

    private const SENSITIVE = ['secret', 'password', 'token', 'hash'];

    private ?User $user = null;

    private ?string $ip = null;

    private bool $paused = false;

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
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, Model|string|null $object = null, ?array $before = null, ?array $after = null): ?AuditLog
    {
        $user = $this->user ?? Auth::user();

        if (! $user instanceof User || ! app(BillingContext::class)->active()) {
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

    public function capture(string $operation, Model $model): void
    {
        if ($this->user === null || $this->paused || in_array($model::class, self::IGNORED, true)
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
