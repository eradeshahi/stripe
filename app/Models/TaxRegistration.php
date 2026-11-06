<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** A place (country, optionally a state) where the merchant collects tax from a given date until it expires. */
#[Unguarded]
class TaxRegistration extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'taxreg';

    protected function casts(): array
    {
        return [
            'active_from' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /** scheduled | active | expired */
    public function status(?CarbonInterface $at = null): string
    {
        $at ??= now();

        return match (true) {
            $this->active_from->greaterThan($at) => 'scheduled',
            $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at) => 'expired',
            default => 'active',
        };
    }

    public function covers(string $country, ?string $state, ?CarbonInterface $at = null): bool
    {
        return $this->status($at) === 'active'
            && $this->country === strtoupper($country)
            && ($this->state === null || ($state !== null && strcasecmp($this->state, $state) === 0));
    }
}
