<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Event extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'evt';

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'previous_attributes' => 'array',
            'pending_webhooks' => 'integer',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** The exact JSON document sent to receivers (stable across retries, so it carries no pending_webhooks). */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'object' => 'event',
            'api_version' => $this->api_version,
            'created' => $this->created_at?->getTimestamp(),
            'data' => array_filter([
                'object' => $this->rawJson('data'),
                'previous_attributes' => $this->rawJson('previous_attributes'),
            ], fn ($value) => $value !== null),
            'livemode' => (bool) $this->livemode,
            // Not in Stripe: rises with every event about data.object.id, so an older one arriving late can be dropped.
            'object_version' => $this->object_version === null ? null : (int) $this->object_version,
            'request' => ['id' => $this->request_id, 'idempotency_key' => $this->idempotency_key],
            'type' => $this->type,
        ];
    }

    /** Decoded without the array cast so empty JSON objects stay `{}` instead of becoming `[]`. */
    private function rawJson(string $key): mixed
    {
        $value = $this->getAttributes()[$key] ?? null;

        return is_string($value) ? json_decode($value) : $value;
    }
}
