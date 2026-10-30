<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Plan extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'code',
        'name',
        'interval',
        'interval_count',
        'base_amount_cents',
        'currency_code',
        'trial_period_days',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'interval_count' => 'int',
        'base_amount_cents' => 'int',
        'trial_period_days' => 'int',
        'metadata' => 'array',
    ];

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}

