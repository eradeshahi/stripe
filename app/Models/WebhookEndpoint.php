<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
#[Hidden(['secret', 'previous_secret'])]
class WebhookEndpoint extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'we';

    /** Set by the services that hand a secret to its owner (create, rotate, URL change); never persisted. */
    public bool $revealSecret = false;

    protected function casts(): array
    {
        return [
            'enabled_events' => 'array',
            'metadata' => 'array',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'datetime',
            'disabled_at' => 'datetime',
            'last_success_at' => 'datetime',
            'first_failure_at' => 'datetime',
            'failure_notified_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function isEnabled(): bool
    {
        return $this->status === 'enabled';
    }

    public function listensTo(string $eventType): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        foreach ($this->enabled_events ?? [] as $pattern) {
            if ($pattern === '*' || $pattern === $eventType
                || (str_ends_with($pattern, '.*') && str_starts_with($eventType, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    public function previousSecretActive(): bool
    {
        return $this->previous_secret !== null
            && $this->previous_secret_expires_at !== null
            && $this->previous_secret_expires_at->gte(now());
    }
}
