<?php

namespace App\Models;

use App\Billing\Support\BillingContext;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Account is nullable (unauthenticated requests), so this model is not auto-scoped: dashboard code
 * must call forCurrentContext().
 */
#[Unguarded]
class RequestLog extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['livemode' => 'boolean', 'status' => 'integer', 'duration_ms' => 'integer'];
    }

    public function scopeForCurrentContext(Builder $query): void
    {
        $context = app(BillingContext::class);

        if (! $context->active()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('account_id', $context->accountId())->where('livemode', $context->livemode());
    }
}
