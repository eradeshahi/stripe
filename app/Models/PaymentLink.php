<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Unguarded]
class PaymentLink extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'plink';

    protected $attributes = ['active' => true, 'allow_promotion_codes' => false];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'allow_promotion_codes' => 'boolean',
            'automatic_tax_enabled' => 'boolean',
            'phone_number_collection' => 'boolean',
            'custom_text' => 'array',
            'shipping_allowed_countries' => 'array',
            'completed_sessions_limit' => 'integer',
            'completed_sessions_count' => 'integer',
            'after_completion' => 'array',
            'subscription_data' => 'array',
            'metadata' => 'array',
        ];
    }

    public static function newToken(): string
    {
        return Str::lower(Str::random(32));
    }

    /** Tenant context comes from the row: callers must re-establish it (BillingContext::runAs) before touching anything else. */
    public static function findByToken(string $token): ?self
    {
        return preg_match('/^[a-z0-9]{32}$/', $token) ? self::withoutGlobalScopes()->where('public_token', $token)->first() : null;
    }

    public function limitReached(): bool
    {
        return $this->completed_sessions_limit !== null && $this->completed_sessions_count >= $this->completed_sessions_limit;
    }

    /** Whether new sessions may be opened (and completed). */
    public function accepting(): bool
    {
        return $this->active && ! $this->limitReached();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PaymentLinkItem::class)->orderBy('position')->orderBy('id');
    }

    /** Public pages live on APP_URL, whatever host the request that asks for the URL came in on. */
    public static function publicUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    public function url(): string
    {
        return self::publicUrl('/l/'.$this->public_token);
    }
}
