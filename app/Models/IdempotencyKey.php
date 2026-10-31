<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class IdempotencyKey extends Model
{
    use BelongsToAccount;

    protected function casts(): array
    {
        return ['livemode' => 'boolean', 'response_status' => 'integer', 'response_body' => 'encrypted'];
    }
}
