<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** An object imported from another billing system: its id there and here. Makes an import safe to re-run. */
#[Unguarded]
class ImportMapping extends Model
{
    use BelongsToAccount;
}
