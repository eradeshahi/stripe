<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits.HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class AuditLog extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'actor_type',
        'actor_id',
        'action',
        'entity_type',
        'entity_id',
        'before_state',
        'after_state',
        'context',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'before_state' => 'array',
        'after_state' => 'array',
        'context' => 'array',
    ];
}

