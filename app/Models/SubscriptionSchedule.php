<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class SubscriptionSchedule extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'sub_sched';

    public const NOT_STARTED = 'not_started';

    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const RELEASED = 'released';

    public const CANCELED = 'canceled';

    protected function casts(): array
    {
        return [
            'default_settings' => 'array',
            'start_date' => 'immutable_datetime',
            'current_phase_position' => 'integer',
            'manages_cancel_at' => 'boolean',
            'canceled_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'expiring_notified_for' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function phases(): HasMany
    {
        return $this->hasMany(SubscriptionSchedulePhase::class, 'schedule_id')->orderBy('position');
    }

    public function isUpdatable(): bool
    {
        return in_array($this->status, [self::NOT_STARTED, self::ACTIVE], true);
    }

    public function currentPhase(): ?SubscriptionSchedulePhase
    {
        return $this->status === self::ACTIVE && $this->current_phase_position !== null
            ? $this->phases->firstWhere('position', $this->current_phase_position)
            : null;
    }
}
