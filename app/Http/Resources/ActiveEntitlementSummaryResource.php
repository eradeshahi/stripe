<?php

namespace App\Http\Resources;

use App\Models\ActiveEntitlement;
use App\Models\ActiveEntitlementSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ActiveEntitlementSummary */
class ActiveEntitlementSummaryResource extends JsonResource
{
    /** Longest entitlements list embedded in a summary; `has_more` flags a truncated one. */
    public const LIMIT = 100;

    public function toArray(Request $request): array
    {
        return [
            'object' => 'entitlements.active_entitlement_summary',
            'customer' => $this->id,
            'entitlements' => self::list($this->id, $this->entitlements),
            'livemode' => (bool) $this->livemode,
        ];
    }

    /**
     * Expansions of the current request must never leak into a stored event, so the items get a fresh request.
     *
     * @param  iterable<ActiveEntitlement>  $entitlements
     * @return array<string, mixed>
     */
    public static function list(string $customerId, iterable $entitlements): array
    {
        $rows = collect($entitlements)->sortBy('feature.lookup_key')->values();
        $bare = new Request;

        return [
            'object' => 'list',
            'data' => $rows->take(self::LIMIT)->map(fn ($e) => (new ActiveEntitlementResource($e))->resolve($bare))->all(),
            'has_more' => $rows->count() > self::LIMIT,
            'url' => '/v1/entitlements/active_entitlements?customer='.$customerId,
        ];
    }
}
