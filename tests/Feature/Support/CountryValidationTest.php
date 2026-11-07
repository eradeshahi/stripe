<?php

namespace Tests\Feature\Support;

use App\Billing\Support\Countries;
use Tests\TestCase;

class CountryValidationTest extends TestCase
{
    public function test_customer_address_and_shipping_accept_any_case_and_store_uppercase(): void
    {
        $this->postJson('/v1/customers', ['address' => ['country' => 'ir'], 'shipping' => ['name' => 'A', 'address' => ['country' => 'de']]], $this->apiHeaders())
            ->assertOk()
            ->assertJsonPath('address.country', 'IR')
            ->assertJsonPath('shipping.address.country', 'DE');
    }

    public function test_unknown_codes_are_rejected_with_the_param(): void
    {
        $headers = $this->apiHeaders();

        foreach (['XX', 'FRA', 'U1', 'A'] as $code) {
            $this->postJson('/v1/customers', ['address' => ['country' => $code]], $headers)
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'parameter_invalid')
                ->assertJsonPath('error.param', 'address.country');
        }

        $this->postJson('/v1/customers', ['shipping' => ['address' => ['country' => 'ZZ']]], $headers)
            ->assertStatus(400)->assertJsonPath('error.param', 'shipping.address.country');
    }

    public function test_tax_registration_rate_and_settings_validate_and_normalize(): void
    {
        $headers = $this->apiHeaders();

        $this->postJson('/v1/tax/registrations', ['country' => 'XX', 'active_from' => 'now'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'country');
        $this->postJson('/v1/tax/registrations', ['country' => 'de', 'active_from' => 'now'], $headers)->assertOk()->assertJsonPath('country', 'DE');

        $rate = ['display_name' => 'VAT', 'percentage' => 19, 'inclusive' => false];
        $this->postJson('/v1/tax_rates', $rate + ['country' => 'QQ'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'country');
        $this->postJson('/v1/tax_rates', $rate + ['country' => 'fr'], $headers)->assertOk()->assertJsonPath('country', 'FR');

        $this->postJson('/v1/tax/settings', ['head_office' => ['address' => ['country' => 'XX']]], $headers)
            ->assertStatus(400)->assertJsonPath('error.param', 'head_office.address.country');
    }

    public function test_payment_method_billing_country_is_validated(): void
    {
        $this->postJson('/v1/payment_methods', [
            'type' => 'card', 'provider' => 'external', 'provider_reference' => 'tok_card_1',
            'card' => ['brand' => 'Visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030],
            'billing_details' => ['address' => ['country' => 'XX']],
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'billing_details.address.country');
    }

    public function test_stored_invalid_country_still_reads(): void
    {
        $customer = $this->makeCustomer(['address' => ['country' => 'ZZ']]);

        $this->getJson("/v1/customers/{$customer->id}", $this->apiHeaders())->assertOk()->assertJsonPath('address.country', 'ZZ');
    }

    public function test_every_literal_country_in_seeders_and_factories_is_valid(): void
    {
        foreach (['database/seeders', 'database/factories'] as $dir) {
            foreach (glob(base_path($dir).'/*.php') as $file) {
                preg_match_all("/['\"]country['\"]\s*=>\s*['\"]([^'\"]*)['\"]/", file_get_contents($file), $m);

                foreach ($m[1] as $code) {
                    $this->assertTrue(Countries::valid($code), "{$file} uses invalid country {$code}");
                }
            }
        }
    }

    public function test_names_cover_every_code_in_the_locale(): void
    {
        $this->assertSame(count(Countries::codes()), count(array_unique(Countries::codes())));
        $this->assertSame('Iran', Countries::names('en')['IR']);
        $this->assertSame('ایران', Countries::names('fa')['IR']);
        $this->assertEqualsCanonicalizing(Countries::codes(), array_keys(Countries::names('fa')));
    }
}
