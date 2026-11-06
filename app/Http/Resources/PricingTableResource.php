<?php

namespace App\Http\Resources;

use App\Models\PricingTable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PricingTable */
class PricingTableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'pricing_table',
            'active' => $this->active,
            'allow_promotion_codes' => $this->allow_promotion_codes,
            'allowed_origins' => $this->allowed_origins ?? [],
            'columns' => array_map(fn (array $column) => [
                'product' => $column['product_id'],
                'highlighted' => (bool) $column['highlighted'],
                'features' => $column['features'] ?? [],
                'button_text' => $column['button_text'] ?? null,
                'prices' => array_map(fn (array $p) => ['price' => $p['price_id'], 'payment_link' => $p['payment_link_id']], $column['prices']),
            ], $this->columns),
            'embed_code' => $this->embedCode(),
            'livemode' => (bool) $this->livemode,
            'name' => $this->name,
            'public_token' => $this->public_token,
            'url' => $this->url(),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
