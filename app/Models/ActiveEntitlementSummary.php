<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Not persisted: the `entitlements.active_entitlement_summary` object, keyed by customer, so EventRecorder can
 * describe it like any other model.
 */
#[Unguarded]
class ActiveEntitlementSummary extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    /** @var Collection<int, ActiveEntitlement> */
    public Collection $entitlements;

    /** @param  Collection<int, ActiveEntitlement>  $entitlements  with `feature` loaded */
    public static function of(Customer $customer, Collection $entitlements): static
    {
        $summary = new static(['id' => $customer->id, 'account_id' => $customer->account_id, 'livemode' => (bool) $customer->livemode]);
        $summary->entitlements = $entitlements->values();

        return $summary;
    }
}
