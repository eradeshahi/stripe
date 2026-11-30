<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Usage of a finalized invoice line that changed afterwards (late or cancelled meter events): the difference, and
 * whether it went to the customer's next invoice (`invoiced`, with its pending invoice item) or was only recorded.
 */
#[Unguarded]
class UsageCorrection extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'uscor';

    public const INVOICED = 'invoiced';

    public const RECORDED = 'recorded';

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'quantity_before' => 'integer',
            'quantity_after' => 'integer',
            'amount' => 'integer',
        ];
    }
}
