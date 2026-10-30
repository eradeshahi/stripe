<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DiscountValidation extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'subscription_id',
        'discount_code',
        'response_payload',
        'is_valid',
        'discount_amount_cents',
        'discount_percentage',
        'validated_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'response_payload' => 'array',
        'is_valid' => 'bool',
        'discount_amount_cents' => 'int',
        'discount_percentage' => 'float',
        'validated_at' => 'immutable_datetime',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}

