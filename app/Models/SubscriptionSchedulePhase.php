<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class SubscriptionSchedulePhase extends Model
{
    use BelongsToAccount;

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'start_date' => 'immutable_datetime',
            'end_date' => 'immutable_datetime',
            'items' => 'array',
            'add_invoice_items' => 'array',
            'discounts' => 'array',
            'default_tax_rates' => 'array',
            'days_until_due' => 'integer',
            'metadata' => 'array',
            'trial_end' => 'immutable_datetime',
            'iterations' => 'integer',
            'duration' => 'array',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(SubscriptionSchedule::class, 'schedule_id');
    }
}
