<?php

namespace App\Filament\Resources\ApiKeys;

use App\Billing\Services\AuditLogger;
use App\Billing\Support\BillingContext;
use App\Models\ApiKey;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class ApiKeyManager
{
    public function __construct(private BillingContext $context, private AuditLogger $audit) {}

    /** @param  array<string, string>|null  $scopes */
    public function create(string $name, string $type, ?array $scopes, ?DateTimeInterface $expiresAt): ApiKey
    {
        $key = ApiKey::issue($this->context->account(), $this->context->livemode(), $type, $name, $scopes, $expiresAt);

        $this->audit->record('api_key.created', $key, after: $this->describe($key));

        return $key;
    }

    public function revoke(ApiKey $key): void
    {
        $key->forceFill(['revoked_at' => now()])->save();

        $this->audit->record('api_key.revoked', $key, ['revoked_at' => null], ['revoked_at' => $key->revoked_at->toIso8601String()]);
    }

    /** Issues a replacement with the same name, type and scopes; the old key stops working after the delay. */
    public function roll(ApiKey $old, int $expireInHours): ApiKey
    {
        return DB::transaction(function () use ($old, $expireInHours): ApiKey {
            $new = ApiKey::issue($this->context->account(), $old->livemode, $old->type, $old->name, $old->scopes);
            $before = ['expires_at' => $old->expires_at?->toIso8601String(), 'revoked_at' => null];

            $expiresAt = now()->addHours($expireInHours);
            if ($old->expires_at !== null && $old->expires_at->lt($expiresAt)) {
                $expiresAt = $old->expires_at;
            }

            $old->forceFill($expireInHours === 0 ? ['revoked_at' => now()] : ['expires_at' => $expiresAt])->save();

            $this->audit->record('api_key.rolled', $old, $before, [
                'new_key_id' => $new->id,
                'expires_at' => $old->expires_at?->toIso8601String(),
                'revoked_at' => $old->revoked_at?->toIso8601String(),
            ]);

            return $new;
        });
    }

    private function describe(ApiKey $key): array
    {
        return [
            'id' => $key->id, 'name' => $key->name, 'type' => $key->type, 'livemode' => $key->livemode,
            'key' => $key->redacted(), 'scopes' => $key->scopes, 'expires_at' => $key->expires_at?->toIso8601String(),
        ];
    }
}
