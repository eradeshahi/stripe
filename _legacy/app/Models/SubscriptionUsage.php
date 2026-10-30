<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories.HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SubscriptionUsage extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var string
     */
    protected $table = 'subscription_usage';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'subscription_item_id',
        'period_start',
        'period_end',
        'quantity',
        'unit_amount_cents',
        'recorded_at',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'period_start' => 'immutable_datetime',
        'period_end' => 'immutable_datetime',
        'quantity' => 'float',
        'unit_amount_cents' => 'int',
        'recorded_at' => 'immutable_datetime',
        'metadata' => 'array',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(SubscriptionItem::class, 'subscription_item_id');
    }
}

