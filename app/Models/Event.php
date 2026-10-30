<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class Event extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'evt';

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'previous_attributes' => 'array',
        ];
    }
}
