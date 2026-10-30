<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Enums\EventType;
use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class EventLog extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var string
     */
    protected $table = 'events';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'event_type',
        'entity_type',
        'entity_id',
        'payload',
        'occurred_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'event_type' => EventType::class,
        'payload' => 'array',
        'occurred_at' => 'immutable_datetime',
    ];
}

