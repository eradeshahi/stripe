<?php

namespace App\Models;

use App\Billing\Payments\RefundStatus;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class Refund extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 're';

    /** issued_via: through the payment's connection, made at the gateway and mirrored from its webhook, or recorded by the merchant. */
    public const VIA_GATEWAY = 'gateway';

    public const VIA_MIRRORED = 'mirrored';

    public const VIA_RECORDED = 'recorded';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => RefundStatus::class,
            'metadata' => 'array',
        ];
    }

    /** The gateway issued or reported this refund and reports its outcome itself (refund_webhooks): only its webhooks change it. */
    public function managedByGateway(): bool
    {
        return in_array($this->issued_via, [self::VIA_GATEWAY, self::VIA_MIRRORED], true)
            && Payment::query()->findOrFail($this->payment_id)->gatewayReportsRefunds();
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
