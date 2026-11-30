<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A complete collection schedule (grace, requests, retries, final action, access cutoff) that a subscription or a
 * customer uses instead of the account's billing settings. See DunningPolicies for how one is chosen.
 */
#[Unguarded]
class DunningPolicy extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'dunp';

    /** The billing settings a policy replaces as a whole. */
    public const FIELDS = [
        'renewal_grace_hours', 'payment_request_interval_hours', 'dunning_retry_days', 'dunning_max_days',
        'final_action', 'mark_uncollectible', 'access_cutoff_days',
    ];

    protected function casts(): array
    {
        return [
            'renewal_grace_hours' => 'integer',
            'payment_request_interval_hours' => 'integer',
            'dunning_retry_days' => 'array',
            'dunning_max_days' => 'integer',
            'mark_uncollectible' => 'boolean',
            'access_cutoff_days' => 'integer',
            'metadata' => 'array',
        ];
    }
}
