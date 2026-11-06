<?php

namespace Tests\Feature\PricingTax;

use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TaxSettingsApiTest extends TestCase
{
    public function test_settings_are_pending_until_the_defaults_and_head_office_are_set(): void
    {
        $headers = $this->apiHeaders();

        $this->getJson('/v1/tax/settings', $headers)->assertOk()
            ->assertJsonPath('object', 'tax.settings')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('status_details.pending.missing_fields', ['defaults.tax_behavior', 'head_office.address.country']);

        $this->postJson('/v1/tax/settings', [
            'defaults' => ['tax_behavior' => 'inclusive'],
            'head_office' => ['address' => ['country' => 'ir', 'city' => 'Tehran', 'line1' => 'Valiasr 1']],
        ], $headers)->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('defaults.tax_behavior', 'inclusive')
            ->assertJsonPath('head_office.address.country', 'IR')
            ->assertJsonPath('head_office.address.line2', null);

        $this->getJson('/v1/tax/settings', $headers)->assertOk()->assertJsonPath('head_office.address.city', 'Tehran');
        $this->assertSame('tax.settings.updated', Event::query()->latest('id')->value('type'));

        // Posting only one part keeps the other.
        $this->postJson('/v1/tax/settings', ['defaults' => ['tax_behavior' => 'exclusive']], $headers)->assertOk()->assertJsonPath('head_office.address.city', 'Tehran');

        $this->postJson('/v1/tax/settings', ['defaults' => ['tax_behavior' => 'sometimes']], $headers)->assertStatus(400);
        $this->postJson('/v1/tax/settings', ['head_office' => ['address' => ['city' => 'Tehran']]], $headers)->assertStatus(400);
        $this->postJson('/v1/tax/settings', ['bogus' => 1], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
    }

    public function test_two_concurrent_first_saves_do_not_fail_on_the_unique_key(): void
    {
        // The rival request inserts its row right after our "no row yet" read.
        $raced = false;
        DB::listen(function ($query) use (&$raced): void {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! preg_match('/["`]tax_settings["`]/', $query->sql)) {
                return;
            }

            $raced = true;
            DB::table('tax_settings')->insert([
                'id' => 'taxset_rival', 'account_id' => $this->billingAccount()->id, 'livemode' => false,
                'head_office' => json_encode(['address' => ['country' => 'IR']]), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->postJson('/v1/tax/settings', ['defaults' => ['tax_behavior' => 'inclusive']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('defaults.tax_behavior', 'inclusive')
            ->assertJsonPath('head_office.address.country', 'IR')
            ->assertJsonPath('status', 'active');

        $this->assertTrue($raced);
        $this->assertSame(1, DB::table('tax_settings')->count());
    }

    public function test_settings_are_scoped_to_the_account_mode_and_key_permissions(): void
    {
        $this->postJson('/v1/tax/settings', ['defaults' => ['tax_behavior' => 'inclusive']], $this->apiHeaders())->assertOk();

        $this->getJson('/v1/tax/settings', $this->apiHeaders(livemode: true))->assertOk()->assertJsonPath('defaults.tax_behavior', null);
        $this->getJson('/v1/tax/settings', $this->apiHeaders(account: $this->createAccount('Other Co')))->assertOk()->assertJsonPath('defaults.tax_behavior', null);

        $reader = $this->restrictedHeaders(['tax_settings' => 'read']);
        $this->getJson('/v1/tax/settings', $reader)->assertOk();
        $this->postJson('/v1/tax/settings', ['defaults' => ['tax_behavior' => 'exclusive']], $reader)->assertStatus(403);
        $this->getJson('/v1/tax/registrations', $reader)->assertStatus(403);
    }

    public function test_registrations_are_created_listed_by_status_and_expired(): void
    {
        $headers = $this->apiHeaders();
        $now = time();

        $active = $this->postJson('/v1/tax/registrations', ['country' => 'ir', 'active_from' => 'now'], $headers)->assertOk()
            ->assertJsonPath('object', 'tax.registration')
            ->assertJsonPath('country', 'IR')
            ->assertJsonPath('status', 'active')
            ->json();
        $scheduled = $this->postJson('/v1/tax/registrations', ['country' => 'US', 'country_options' => ['us' => ['state' => 'ca']], 'active_from' => $now + 86400], $headers)->assertOk()
            ->assertJsonPath('status', 'scheduled')->assertJsonPath('country_options.us.state', 'CA')->json();

        $this->getJson('/v1/tax/registrations', $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/tax/registrations?status=scheduled', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduled['id']);
        $this->getJson('/v1/tax/registrations?status=expired', $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/v1/tax/registrations/{$active['id']}", $headers)->assertOk()->assertJsonPath('country', 'IR');
        $this->getJson('/v1/tax/registrations?status=nope', $headers)->assertStatus(400);

        // Only a scheduled registration can move its start.
        $this->postJson("/v1/tax/registrations/{$active['id']}", ['active_from' => $now + 100], $headers)->assertStatus(400);
        $this->postJson("/v1/tax/registrations/{$scheduled['id']}", ['active_from' => $now + 200000], $headers)->assertOk()->assertJsonPath('active_from', $now + 200000);

        $this->postJson("/v1/tax/registrations/{$active['id']}", ['expires_at' => $now + 3600], $headers)->assertOk()->assertJsonPath('status', 'active');
        $this->travel(2)->hours();
        $this->getJson("/v1/tax/registrations/{$active['id']}", $headers)->assertJsonPath('status', 'expired');
        $this->getJson('/v1/tax/registrations?status=expired', $headers)->assertJsonCount(1, 'data');
        $this->getJson('/v1/tax/registrations?status=active', $headers)->assertJsonCount(0, 'data');
        // Expired is final: reviving it could leave two live registrations for one place.
        $this->postJson("/v1/tax/registrations/{$active['id']}", ['expires_at' => ''], $headers)->assertStatus(400);
        $this->postJson("/v1/tax/registrations/{$scheduled['id']}", ['expires_at' => $now - 86400], $headers)->assertStatus(400)->assertJsonPath('error.param', 'expires_at');

        $this->getJson('/v1/tax/registrations/taxreg_missing', $headers)->assertStatus(404);
    }

    public function test_registrations_reject_duplicates_and_bad_dates(): void
    {
        $headers = $this->apiHeaders();

        $this->postJson('/v1/tax/registrations', ['country' => 'IR'], $headers)->assertStatus(400);
        $this->postJson('/v1/tax/registrations', ['country' => 'IR', 'active_from' => 'tomorrow'], $headers)->assertStatus(400);
        $this->postJson('/v1/tax/registrations', ['country' => 'IR', 'active_from' => 2000, 'expires_at' => 1000], $headers)->assertStatus(400)->assertJsonPath('error.param', 'expires_at');

        $this->postJson('/v1/tax/registrations', ['country' => 'IR', 'active_from' => 'now'], $headers)->assertOk();
        $this->postJson('/v1/tax/registrations', ['country' => 'IR', 'active_from' => 'now'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'country');
        // A state registration is a different place.
        $this->postJson('/v1/tax/registrations', ['country' => 'IR', 'state' => 'TE', 'active_from' => 'now'], $headers)->assertOk();
    }
}
