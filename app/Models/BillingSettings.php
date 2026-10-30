<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per account + mode. Without a row the defaults from config/billing.php apply.
 */
#[Unguarded]
class BillingSettings extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'bset';

    public const FINAL_ACTIONS = ['cancel', 'unpaid', 'keep_past_due'];

    protected $table = 'billing_settings';

    protected function casts(): array
    {
        return [
            'renewal_grace_hours' => 'integer',
            'payment_request_interval_hours' => 'integer',
            'dunning_retry_days' => 'array',
            'dunning_max_days' => 'integer',
            'mark_uncollectible' => 'boolean',
            'incomplete_expiry_hours' => 'integer',
        ];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return config('billing.collection') + ['invoice_prefix' => null];
    }

    /** The effective settings of the active account + mode (an unsaved instance holding defaults when none were stored). */
    public static function current(): self
    {
        return self::query()->first() ?? new self(self::defaults());
    }
}
