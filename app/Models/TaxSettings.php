<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per account + mode (like BillingSettings): the tax defaults and head office of the merchant.
 */
#[Unguarded]
class TaxSettings extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'taxset';

    /** Used when automatic tax meets a price whose tax_behavior is unspecified and no default is set. */
    public const FALLBACK_BEHAVIOR = 'exclusive';

    protected $table = 'tax_settings';

    protected function casts(): array
    {
        return ['head_office' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function effectiveBehavior(): string
    {
        return $this->default_tax_behavior ?? self::FALLBACK_BEHAVIOR;
    }

    /** @return list<string> fields still missing for the settings to count as active */
    public function missingFields(): array
    {
        return array_values(array_filter([
            $this->default_tax_behavior === null ? 'defaults.tax_behavior' : null,
            empty($this->head_office['address']['country'] ?? null) ? 'head_office.address.country' : null,
        ]));
    }
}
