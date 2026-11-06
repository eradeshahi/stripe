<?php

namespace App\Models;

use App\Billing\Support\AccountAccess;
use App\Billing\Support\HasPrefixedId;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Not tenant-scoped on purpose: keys are looked up by hash before any account is known.
 */
#[Unguarded]
#[Hidden(['hash'])]
class ApiKey extends Model
{
    use HasPrefixedId;

    public const ID_PREFIX = 'ak';

    public const SECRET = 'secret';

    public const RESTRICTED = 'restricted';

    /** The full key, only set on the instance returned by issue(). */
    public ?string $plaintext = null;

    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'scopes' => 'array',
            'last_used_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  array<string, string>|null  $scopes  restricted keys only, e.g. ['customers' => 'read']
     */
    public static function issue(
        Account $account,
        bool $livemode,
        string $type = self::SECRET,
        ?string $name = null,
        ?array $scopes = null,
        ?DateTimeInterface $expiresAt = null,
    ): static {
        if ($type === self::RESTRICTED) {
            foreach ($scopes ?? [] as $level) {
                if (! in_array($level, ['read', 'write', 'none'], true)) {
                    throw new InvalidArgumentException("Invalid scope level '{$level}'.");
                }
            }
        } else {
            $scopes = null;
        }

        if ($livemode) {
            AccountAccess::assertLiveEnabled($account);
        }

        $head = ($type === self::RESTRICTED ? 'rk' : 'sk').($livemode ? '_live_' : '_test_');
        $plain = $head.Str::random(48);

        $key = static::create([
            'account_id' => $account->getKey(),
            'livemode' => $livemode,
            'type' => $type,
            'name' => $name,
            'prefix' => substr($plain, 0, strlen($head) + 4),
            'last4' => substr($plain, -4),
            'hash' => self::hashOf($plain),
            'scopes' => $scopes,
            'expires_at' => $expiresAt,
        ]);

        $key->plaintext = $plain;

        return $key;
    }

    public static function hashOf(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function findByToken(string $plain): ?static
    {
        return static::query()->where('hash', self::hashOf($plain))->first();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isRestricted(): bool
    {
        return $this->type === self::RESTRICTED;
    }

    /** Write permission implies read; a "*" scope acts as the default for unlisted resources. */
    public function allows(string $resource, string $level): bool
    {
        if (! $this->isRestricted()) {
            return true;
        }

        $granted = $this->scopes[$resource] ?? $this->scopes['*'] ?? 'none';

        return $granted === 'write' || ($granted === 'read' && $level === 'read');
    }

    public function redacted(): string
    {
        return $this->prefix.'...'.$this->last4;
    }
}
