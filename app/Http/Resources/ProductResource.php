<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'product',
            'active' => (bool) ($this->active ?? true),
            'created' => $this->created_at?->getTimestamp(),
            'default_price' => Expand::value(
                $request, 'default_price', $this->default_price_id,
                Expand::has($request, 'default_price') ? $this->defaultPrice : null, PriceResource::class,
            ),
            'description' => $this->description,
            'images' => $this->images ?? [],
            'livemode' => (bool) $this->livemode,
            'marketing_features' => $this->marketing_features ?? [],
            'metadata' => (object) ($this->metadata ?? []),
            'name' => $this->name,
            'statement_descriptor' => $this->statement_descriptor,
            'unit_label' => $this->unit_label,
            'updated' => $this->updated_at?->getTimestamp(),
            'url' => $this->url,
        ];
    }
}
