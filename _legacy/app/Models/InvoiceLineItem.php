<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class InvoiceLineItem extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'invoice_id',
        'description',
        'quantity',
        'unit_amount_cents',
        'total_cents',
        'type',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'float',
        'unit_amount_cents' => 'int',
        'total_cents' => 'int',
        'metadata' => 'array',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}

