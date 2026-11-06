<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class ReportRun extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'frr';

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /**
     * Event snapshots (webhooks, /v1/events) carry the plain download url, which needs an API key with report_runs
     * read access; only API responses carry the signed one.
     */
    public bool $signedUrl = true;

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'file_size' => 'integer',
            'succeeded_at' => 'immutable_datetime',
        ];
    }
}
