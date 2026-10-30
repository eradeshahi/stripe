<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Enums\WebhookStatus;
use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WebhookRequest extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'invoice_id',
        'target_service',
        'http_method',
        'url',
        'payload',
        'headers',
        'status',
        'response_status_code',
        'response_body',
        'attempt',
        'max_attempts',
        'next_retry_at',
        'last_error',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'payload' => 'array',
        'headers' => 'array',
        'status' => WebhookStatus::class,
        'response_body' => 'array',
        'attempt' => 'int',
        'max_attempts' => 'int',
        'next_retry_at' => 'immutable_datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function hasReachedMaxAttempts(): bool
    {
        return $this->attempt >= $this->max_attempts;
    }
}

