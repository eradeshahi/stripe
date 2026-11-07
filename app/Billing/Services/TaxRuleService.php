<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Http\Rules\CountryCode;
use App\Models\TaxRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** The tax rules behind automatic tax; maintained in the dashboard (Settings > Tax rules). */
class TaxRuleService
{
    /** @param  array<string, mixed>  $input */
    public function create(array $input): TaxRule
    {
        $data = $this->validated($input, partial: false);
        $data += ['active' => true, 'state' => null, 'tax_type' => null];

        if ($data['active']) {
            $this->assertFree($data['country'], $data['state'], null);
        }

        return TaxRule::create($data);
    }

    /** @param  array<string, mixed>  $input */
    public function update(TaxRule $rule, array $input): TaxRule
    {
        $data = $this->validated($input, partial: true);
        $country = $data['country'] ?? $rule->country;
        $state = array_key_exists('state', $data) ? $data['state'] : $rule->state;

        if (($data['active'] ?? $rule->active) && array_intersect_key($data, array_flip(['country', 'state', 'active']))) {
            $this->assertFree($country, $state, $rule);
        }

        $rule->update($data);

        return $rule;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = Validator::make($input, [
            'country' => [$required, 'string', new CountryCode],
            'state' => ['nullable', 'string', 'max:10'],
            'percentage' => [$required, 'numeric', 'regex:/^\d{1,3}(\.\d{1,4})?$/', 'between:0,100'],
            'display_name' => [$required, 'string', 'max:50'],
            'tax_type' => ['nullable', Rule::in(TaxRateService::TAX_TYPES)],
            'active' => ['sometimes', 'boolean'],
        ])->validate();

        isset($data['country']) && $data['country'] = strtoupper($data['country']);
        array_key_exists('state', $data) && $data['state'] = ($data['state'] ?? '') === '' ? null : strtoupper($data['state']);

        return $data;
    }

    /** One active rule per country and state, so the rate for a customer is never ambiguous. */
    private function assertFree(string $country, ?string $state, ?TaxRule $except): void
    {
        $taken = TaxRule::query()->where('active', true)->where('country', $country)
            ->when($state, fn ($q) => $q->where('state', $state), fn ($q) => $q->whereNull('state'))
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists();

        if ($taken) {
            throw BillingException::invalid('There is already an active tax rule for :place.', 'country', replace: ['place' => $country.($state ? " ({$state})" : '')]);
        }
    }
}
