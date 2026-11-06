<?php

namespace App\Http\Resources;

use App\Models\TaxSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxSettings */
class TaxSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $missing = $this->missingFields();
        $address = $this->head_office['address'] ?? null;

        return [
            'object' => 'tax.settings',
            'defaults' => ['tax_behavior' => $this->default_tax_behavior, 'tax_code' => null],
            'head_office' => $address ? ['address' => array_merge(
                array_fill_keys(['line1', 'line2', 'city', 'state', 'postal_code', 'country'], null),
                $address,
            )] : null,
            'livemode' => (bool) $this->livemode,
            'status' => $missing === [] ? 'active' : 'pending',
            'status_details' => $missing === [] ? ['active' => (object) []] : ['pending' => ['missing_fields' => $missing]],
        ];
    }
}
