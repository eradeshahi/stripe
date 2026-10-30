<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SubscriptionItem extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'subscription_id',
        'plan_feature_id',
        'addon_code',
        'quantity',
        'unit_amount_cents',
        'usage_type',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'int',
        'unit_amount_cents' => 'int',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(PlanFeature::class, 'plan_feature_id');
    }

    public function usage(): HasMany
    {
        return $this->hasMany(SubscriptionUsage::class);
    }
}

