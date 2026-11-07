<?php

namespace App\Billing\Services;

use App\Billing\Support\Patch;
use App\Http\Resources\TaxRateResource;
use App\Http\Rules\CountryCode;
use App\Http\Rules\Metadata;
use App\Models\TaxRate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaxRateService
{
    public const TAX_TYPES = [
        'amusement_tax', 'communications_tax', 'gst', 'hst', 'igst', 'jct', 'lease_tax', 'pst', 'qst', 'retail_delivery_fee',
        'rst', 'sales_tax', 'service_tax', 'vat', 'cgst', 'sgst', 'cst', 'tds', 'withholding',
    ];

    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): TaxRate
    {
        $data = Validator::make($input, $this->rules() + [
            'display_name' => ['required', 'string', 'max:50'],
            'percentage' => ['required', 'numeric', 'regex:/^\d{1,3}(\.\d{1,4})?$/', 'between:0,100'],
            'inclusive' => ['required', 'boolean'],
            'country' => ['nullable', 'string', new CountryCode],
            'state' => ['nullable', 'string', 'max:10'],
            'tax_type' => ['nullable', Rule::in(self::TAX_TYPES)],
        ])->validate();

        return DB::transaction(function () use ($data): TaxRate {
            $rate = TaxRate::create([
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? null,
                'jurisdiction' => $data['jurisdiction'] ?? null,
                'percentage' => $data['percentage'],
                'inclusive' => $data['inclusive'],
                'active' => $data['active'] ?? true,
                'country' => isset($data['country']) ? strtoupper($data['country']) : null,
                'state' => $data['state'] ?? null,
                'tax_type' => $data['tax_type'] ?? null,
                'metadata' => Patch::metadata(null, $data['metadata'] ?? []),
            ]);

            $this->events->record('tax_rate.created', $rate);

            return $rate;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(TaxRate $rate, array $input): TaxRate
    {
        $data = Validator::make($input, $this->rules() + ['display_name' => ['sometimes', 'required', 'string', 'max:50']])->validate();

        return DB::transaction(function () use ($rate, $data): TaxRate {
            $before = (new TaxRateResource($rate))->resolve();

            foreach (['display_name', 'description', 'jurisdiction', 'active'] as $field) {
                if (array_key_exists($field, $data)) {
                    $rate->{$field} = $data[$field];
                }
            }

            if (array_key_exists('metadata', $data)) {
                $rate->metadata = Patch::metadata($rate->metadata, $data['metadata']);
            }

            if ($rate->isDirty()) {
                $rate->save();
                $this->events->record('tax_rate.updated', $rate, Patch::previous($before, (new TaxRateResource($rate))->resolve()));
            }

            return $rate;
        });
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'active' => ['boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'jurisdiction' => ['nullable', 'string', 'max:50'],
            'metadata' => ['nullable', new Metadata],
        ];
    }
}
