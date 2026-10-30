<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use App\Http\Resources\TaxIdResource;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
#[UseResource(TaxIdResource::class)]
class CustomerTaxId extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'txi';

    public const MAX_PER_CUSTOMER = 5;

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** Country is the type's ISO prefix ("gb_vat" => GB); regional types such as eu_vat have none. */
    public static function countryFor(string $type): ?string
    {
        $prefix = explode('_', $type, 2)[0];

        return str_contains($type, '_') && strlen($prefix) === 2 && $prefix !== 'eu' ? strtoupper($prefix) : null;
    }
}
