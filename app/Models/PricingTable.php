<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class PricingTable extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'prctbl';

    protected $attributes = ['active' => true, 'allow_promotion_codes' => false];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'allow_promotion_codes' => 'boolean',
            'columns' => 'array',
            'allowed_origins' => 'array',
            'appearance' => 'array',
        ];
    }

    public static function findByToken(string $token): ?self
    {
        return preg_match('/^[a-z0-9]{32}$/', $token) ? self::withoutGlobalScopes()->where('public_token', $token)->first() : null;
    }

    public function url(): string
    {
        return PaymentLink::publicUrl('/pricing-table/'.$this->public_token);
    }

    public function embedCode(): string
    {
        return '<script async src="'.PaymentLink::publicUrl('/js/pricing-table.js').'" data-pricing-table-id="'.$this->id
            .'" data-public-token="'.$this->public_token.'"></script>';
    }

    /** @return list<string> */
    public function paymentLinkIds(): array
    {
        return collect($this->columns)->flatMap(fn (array $column) => array_column($column['prices'] ?? [], 'payment_link_id'))->unique()->values()->all();
    }
}
