<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use App\Http\Rules\CountryCode;
use Illuminate\Validation\Rule;

/**
 * Stripe's shipping_address_collection{allowed_countries} and consent_collection{terms_of_service}, shared by checkout
 * sessions and payment links. promotions and payment_method_reuse_agreement need features this platform lacks.
 */
final class CheckoutCollection
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'shipping_address_collection' => ['nullable', 'array'],
            'shipping_address_collection.allowed_countries' => ['required_with:shipping_address_collection', 'array', 'min:1', 'max:'.count(Countries::codes())],
            'shipping_address_collection.allowed_countries.*' => ['string', new CountryCode],
            'consent_collection' => ['nullable', 'array'],
            'consent_collection.terms_of_service' => ['nullable', Rule::in(['none', 'required'])],
        ];
    }

    /**
     * An empty string unsets either parameter; unknown and unsupported keys are refused.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function prepare(array $input): array
    {
        foreach (['shipping_address_collection' => ['allowed_countries'], 'consent_collection' => ['terms_of_service']] as $param => $known) {
            if (($input[$param] ?? null) === '') {
                $input[$param] = null;
            }

            foreach (is_array($input[$param] ?? null) ? array_keys($input[$param]) : [] as $key) {
                if (in_array($key, $known, true)) {
                    continue;
                }

                $unsupported = $param === 'consent_collection' && in_array($key, ['promotions', 'payment_method_reuse_agreement'], true);

                throw new BillingException(
                    $unsupported ? ':param[:key] is not supported.' : 'Received unknown parameter: :param[:key]',
                    param: "{$param}[{$key}]",
                    errorCode: $unsupported ? 'parameter_unsupported' : 'parameter_unknown',
                    replace: ['param' => $param, 'key' => $key],
                );
            }
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>|null  $collection  validated shipping_address_collection
     * @return list<string>|null
     */
    public static function countries(?array $collection): ?array
    {
        return $collection === null ? null : array_values(array_unique(array_map(Countries::normalize(...), $collection['allowed_countries'])));
    }

    /** @param  array<string, mixed>|null  $consent  validated consent_collection */
    public static function terms(?array $consent): ?string
    {
        return $consent['terms_of_service'] ?? null;
    }

    /**
     * The text parts need their feature; required consent needs something to agree to: the account's terms of service
     * URL (Settings > Account) or a custom_text[terms_of_service_acceptance] message.
     *
     * @param  array<string, mixed>|null  $customText  stored form
     * @param  list<string>|null  $countries
     */
    public static function assertConsistent(?array $customText, ?array $countries, ?string $terms, bool $checkTermsUrl = true): void
    {
        if (isset($customText['shipping_address']) && ! $countries) {
            throw BillingException::invalid('custom_text[shipping_address] can only be set when shipping_address_collection is set.', 'custom_text[shipping_address]');
        }

        if (isset($customText['terms_of_service_acceptance']) && $terms !== 'required') {
            throw BillingException::invalid('custom_text[terms_of_service_acceptance] can only be set when consent_collection[terms_of_service] is required.', 'custom_text[terms_of_service_acceptance]');
        }

        if ($checkTermsUrl && $terms === 'required' && ! isset($customText['terms_of_service_acceptance']) && self::termsUrl() === null) {
            throw BillingException::invalid('Collecting consent to your terms of service needs a terms of service URL in the account settings, or a custom_text[terms_of_service_acceptance] message.', 'consent_collection[terms_of_service]');
        }
    }

    public static function termsUrl(): ?string
    {
        $url = app(BillingContext::class)->account()->settings['terms_of_service_url'] ?? null;

        return is_string($url) && preg_match('#^https?://#i', $url) ? $url : null;
    }

    /** @return array<string, mixed>|null */
    public static function consentResource(?string $terms): ?array
    {
        return $terms === null ? null : ['payment_method_reuse_agreement' => null, 'promotions' => 'none', 'terms_of_service' => $terms];
    }

    /**
     * @param  list<string>|null  $countries
     * @return array{allowed_countries: list<string>}|null
     */
    public static function shippingResource(?array $countries): ?array
    {
        return $countries ? ['allowed_countries' => $countries] : null;
    }
}
