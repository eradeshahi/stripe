<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class MeterEventError extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'mee';
}
