<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PlanFeature extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'plan_id',
        'name',
        'value',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}

