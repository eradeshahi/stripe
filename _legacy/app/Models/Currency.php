<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class Currency extends Model
{
    use HasFactory;

    /**
     * @var string
     */
    protected $primaryKey = 'code';

    /**
     * @var bool
     */
    public $incrementing = false;

    /**
     * @var string
     */
    protected $keyType = 'string';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'code',
        'symbol',
        'exchange_rate_to_default',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'exchange_rate_to_default' => 'float',
    ];
}

