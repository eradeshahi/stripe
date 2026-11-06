<?php

namespace App\Billing\Services;

use App\Billing\Support\Patch;
use App\Http\Resources\TaxSettingsResource;
use App\Models\TaxSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaxSettingsService
{
    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $input  defaults[tax_behavior], head_office[address][...] */
    public function update(array $input): TaxSettings
    {
        $data = Validator::make($input, [
            'defaults' => ['nullable', 'array'],
            'defaults.tax_behavior' => ['nullable', Rule::in(['inclusive', 'exclusive'])],
            'defaults.tax_code' => ['nullable', 'string', 'max:50'],
            'head_office' => ['nullable', 'array'],
            'head_office.address' => ['required_with:head_office', 'array'],
            'head_office.address.country' => ['required_with:head_office.address', 'string', 'alpha', 'size:2'],
            'head_office.address.line1' => ['nullable', 'string', 'max:200'],
            'head_office.address.line2' => ['nullable', 'string', 'max:200'],
            'head_office.address.city' => ['nullable', 'string', 'max:100'],
            'head_office.address.state' => ['nullable', 'string', 'max:100'],
            'head_office.address.postal_code' => ['nullable', 'string', 'max:20'],
        ])->validate();

        return DB::transaction(function () use ($data): TaxSettings {
            $settings = TaxSettings::current();
            $before = (new TaxSettingsResource($settings))->resolve();

            if (isset($data['defaults']['tax_behavior'])) {
                $settings->default_tax_behavior = $data['defaults']['tax_behavior'];
            }

            if (! empty($data['head_office']['address'])) {
                $address = array_filter($data['head_office']['address'], fn ($value) => $value !== null && $value !== '');
                $address['country'] = strtoupper($address['country']);
                $settings->head_office = ['address' => $address];
            }

            $settings->save();
            $previous = Patch::previous($before, (new TaxSettingsResource($settings))->resolve());

            if ($previous !== []) {
                $this->events->record('tax.settings.updated', $settings, $previous);
            }

            return $settings;
        });
    }
}
