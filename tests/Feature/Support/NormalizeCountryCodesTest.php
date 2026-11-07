<?php

namespace Tests\Feature\Support;

use App\Models\TaxRate;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NormalizeCountryCodesTest extends TestCase
{
    public function test_it_reports_then_fixes_codes_saved_before_the_iso_check_and_never_drops_unknown_ones(): void
    {
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer);
        $rate = TaxRate::create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false]);
        $account = $this->billingAccount()->id;

        DB::table('customers')->where('id', $customer->id)->update([
            'address' => json_encode(['line1' => 'Main St 1', 'country' => 'uk']),
            'shipping' => json_encode(['name' => 'Ana', 'address' => ['country' => ' de ']]),
        ]);
        DB::table('payment_methods')->where('id', $method->id)->update(['billing_details' => json_encode(['address' => ['country' => 'XX']])]);
        DB::table('tax_rates')->where('id', $rate->id)->update(['country' => 'el']);
        DB::table('accounts')->where('id', $account)->update(['country' => 'ir']);

        $this->artisan('billing:countries:normalize')
            ->expectsOutputToContain('1 stored value(s) are not ISO 3166-1 codes')
            ->expectsOutputToContain('4 country code(s) would be normalized')
            ->assertSuccessful();
        $this->assertSame('uk', json_decode(DB::table('customers')->where('id', $customer->id)->value('address'), true)['country'], 'a report changes nothing');

        $this->artisan('billing:countries:normalize', ['--fix' => true])->expectsOutputToContain('4 country code(s) normalized.')->assertSuccessful();

        $row = DB::table('customers')->where('id', $customer->id)->first();
        $this->assertSame(['line1' => 'Main St 1', 'country' => 'GB'], json_decode($row->address, true));
        $this->assertSame(['name' => 'Ana', 'address' => ['country' => 'DE']], json_decode($row->shipping, true));
        $this->assertSame('GR', DB::table('tax_rates')->where('id', $rate->id)->value('country'));
        $this->assertSame('IR', DB::table('accounts')->where('id', $account)->value('country'));
        $this->assertSame('XX', json_decode(DB::table('payment_methods')->where('id', $method->id)->value('billing_details'), true)['address']['country']);

        $this->artisan('billing:countries:normalize')->expectsOutputToContain('No country code needs normalizing.')->assertSuccessful();
    }
}
