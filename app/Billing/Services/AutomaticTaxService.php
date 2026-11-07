<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Countries;
use App\Billing\Support\QuoteTerms;
use App\Models\Customer;
use App\Models\Price;
use App\Models\TaxRate;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\TaxSettings;
use Carbon\CarbonInterface;

/**
 * Automatic tax without an external provider. Where the customer is (shipping address, else billing address) and
 * whether the merchant has an active registration there decides if tax is charged; the account's tax rule for
 * that country (or state) gives the rate; the price's tax_behavior (else the account default) decides whether
 * it is inclusive. The result is handed to the ordinary TaxCalculator as TaxRate rows flagged `automatic`.
 */
class AutomaticTaxService
{
    public const COMPLETE = 'complete';

    public const REQUIRES_LOCATION = 'requires_location_inputs';

    /** @return array{country: string, state: ?string}|null */
    public function locationOf(?Customer $customer): ?array
    {
        foreach ([$customer?->shipping['address'] ?? null, $customer?->address] as $address) {
            $country = strtoupper(trim((string) ($address['country'] ?? '')));

            // A listed code, or a two-letter one stored before codes were checked: those kept their tax location.
            if (Countries::valid($country) || (strlen($country) === 2 && ctype_alpha($country))) {
                $state = trim((string) ($address['state'] ?? ''));

                return ['country' => $country, 'state' => $state === '' ? null : strtoupper($state)];
            }
        }

        return null;
    }

    /** Stripe: a customer without a usable location cannot be taxed, so finalizing (or subscribing) fails. */
    public function assertLocation(?Customer $customer): void
    {
        if (! QuoteTerms::active() && $this->status($customer) === self::REQUIRES_LOCATION) {
            throw new BillingException(
                'The customer has no valid tax location: add an address with a country to the customer, or mark it tax exempt.',
                param: 'customer',
                errorCode: 'customer_tax_location_invalid',
            );
        }
    }

    public function status(?Customer $customer): string
    {
        return $this->locationOf($customer) === null && ! $this->exempt($customer) ? self::REQUIRES_LOCATION : self::COMPLETE;
    }

    /**
     * Swaps the manual tax rates of calculator lines for the automatic ones.
     *
     * @param  list<array<string, mixed>>  $lines  as InvoiceService::calculatorLine() builds them (price_id is used)
     * @return array{lines: list<array<string, mixed>>, status: string}
     */
    public function apply(array $lines, ?Customer $customer, string $currency, ?CarbonInterface $at = null): array
    {
        $locked = QuoteTerms::automaticRates();
        $status = $locked === null ? $this->status($customer) : self::COMPLETE;
        $location = $this->locationOf($customer);
        $rule = $status === self::COMPLETE && $location && ! $this->exempt($customer) ? $this->ruleFor($location, $at ?? now()) : null;
        $prices = $rule ? Price::query()->whereIn('id', array_filter(array_column($lines, 'price_id')))->get()->keyBy('id') : collect();
        $default = TaxSettings::current()->effectiveBehavior();
        $rates = [];

        foreach ($lines as $i => $line) {
            $price = (string) ($line['price_id'] ?? '');

            // A quote being accepted bills the rate it locked, whatever the registrations and settings say now.
            if ($locked !== null && array_key_exists($price, $locked)) {
                $lines[$i]['tax_rate_ids'] = $locked[$price] ? [$locked[$price]] : [];

                continue;
            }

            $behavior = $rule ? $this->behavior($prices[$line['price_id'] ?? null] ?? null, $currency, $default) : null;

            $lines[$i]['tax_rate_ids'] = $rule ? [($rates[$behavior] ??= $this->rate($rule, $location, $behavior === 'inclusive'))->id] : [];
        }

        return ['lines' => $lines, 'status' => $status];
    }

    private function exempt(?Customer $customer): bool
    {
        return ! in_array($customer?->tax_exempt, [null, 'none'], true);
    }

    /** The rule that applies, once the merchant is registered where the customer is. */
    private function ruleFor(array $location, CarbonInterface $at): ?TaxRule
    {
        $registered = TaxRegistration::query()->where('country', $location['country'])->get()
            ->contains(fn (TaxRegistration $registration) => $registration->covers($location['country'], $location['state'], $at));

        if (! $registered) {
            return null;
        }

        $rules = TaxRule::query()->where('country', $location['country'])->where('active', true)->get();

        return $rules->first(fn (TaxRule $rule) => $rule->state !== null && $location['state'] !== null && strcasecmp($rule->state, $location['state']) === 0)
            ?? $rules->first(fn (TaxRule $rule) => $rule->state === null);
    }

    private function behavior(?Price $price, string $currency, string $default): string
    {
        $own = $price?->taxBehaviorIn($currency);

        return in_array($own, ['inclusive', 'exclusive'], true) ? $own : $default;
    }

    /** @param  array{country: string, state: ?string}  $location */
    private function rate(TaxRule $rule, array $location, bool $inclusive): TaxRate
    {
        $match = [
            'automatic' => true, 'country' => $rule->country, 'state' => $rule->state, 'percentage' => $rule->percentage,
            'inclusive' => $inclusive, 'display_name' => $rule->display_name,
        ];

        return TaxRate::query()->where($match)->first() ?? TaxRate::create($match + [
            'jurisdiction' => $rule->country,
            'tax_type' => $rule->tax_type,
            'active' => true,
        ]);
    }
}
