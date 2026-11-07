<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Timestamp;
use App\Http\Rules\CountryCode;
use App\Models\TaxRegistration;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Validator;

class TaxRegistrationService
{
    /**
     * @param  array<string, mixed>  $input  country, state, active_from ("now"|ts), expires_at, country_options[<country>][state]
     */
    public function create(array $input): TaxRegistration
    {
        $data = Validator::make($input, [
            'country' => ['required', 'string', new CountryCode],
            'state' => ['nullable', 'string', 'max:10'],
            'country_options' => ['nullable', 'array'],
            'active_from' => ['required', $this->timestampRule()],
            'expires_at' => ['nullable', $this->timestampRule()],
        ])->validate();

        $country = strtoupper($data['country']);
        $state = $data['state'] ?? $data['country_options'][strtolower($country)]['state'] ?? null;
        $state = $state === null || $state === '' ? null : strtoupper((string) $state);
        $from = $this->time($data['active_from']);
        $until = isset($data['expires_at']) ? $this->time($data['expires_at']) : null;

        if ($until && $until->lessThanOrEqualTo($from)) {
            throw BillingException::invalid('expires_at must be after active_from.', 'expires_at');
        }

        $duplicate = TaxRegistration::query()->where('country', $country)->when($state, fn ($q) => $q->where('state', $state), fn ($q) => $q->whereNull('state'))
            ->get()->contains(fn (TaxRegistration $registration) => $registration->status() !== 'expired');

        if ($duplicate) {
            throw BillingException::invalid('A registration for :place already exists; expire it first.', 'country', replace: ['place' => $country.($state ? " ({$state})" : '')]);
        }

        return TaxRegistration::create(['country' => $country, 'state' => $state, 'active_from' => $from, 'expires_at' => $until]);
    }

    /** @param  array<string, mixed>  $input  expires_at ("now"|ts), active_from (only while scheduled) */
    public function update(TaxRegistration $registration, array $input): TaxRegistration
    {
        $data = Validator::make($input, [
            'active_from' => ['nullable', $this->timestampRule()],
            'expires_at' => ['nullable', $this->timestampRule()],
        ])->validate();

        // An expired registration is history; register again instead (also keeps one live registration per place).
        if ($registration->status() === 'expired') {
            throw BillingException::invalid('An expired registration cannot be changed; create a new one.', 'expires_at');
        }

        if (isset($data['expires_at']) && $this->time($data['expires_at'])->lessThan(CarbonImmutable::now()->subMinute())) {
            throw BillingException::invalid('expires_at cannot be in the past; use "now" to expire the registration.', 'expires_at');
        }

        if (isset($data['active_from'])) {
            if ($registration->status() !== 'scheduled') {
                throw BillingException::invalid('active_from can only be changed while the registration is scheduled.', 'active_from');
            }

            $registration->active_from = $this->time($data['active_from']);
        }

        if (array_key_exists('expires_at', $data)) {
            $registration->expires_at = $data['expires_at'] === null ? null : $this->time($data['expires_at']);
        }

        if ($registration->expires_at && $registration->expires_at->lessThanOrEqualTo($registration->active_from)) {
            throw BillingException::invalid('expires_at must be after active_from.', 'expires_at');
        }

        $registration->save();

        return $registration;
    }

    private function time(string|int $value): CarbonImmutable
    {
        return $value === 'now' ? CarbonImmutable::now() : CarbonImmutable::createFromTimestampUTC((int) $value);
    }

    private function timestampRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== 'now' && ! (Timestamp::isValid($value) && (int) $value >= 0)) {
                $fail("The {$attribute} must be \"now\" or a Unix timestamp.");
            }
        };
    }
}
