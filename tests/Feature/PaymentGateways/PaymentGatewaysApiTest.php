<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class PaymentGatewaysApiTest extends TestCase
{
    private const SECRET = 'acme_secret_key_9876';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
    }

    private function create(array $params = [], ?array $headers = null)
    {
        return $this->postJson('/v1/payment_gateways', $params + [
            'driver' => 'acme',
            'name' => 'Acme main',
            'credentials' => ['merchant_id' => 'm_42', 'api_key' => self::SECRET],
        ], $headers ?? $this->apiHeaders());
    }

    public function test_drivers_are_listed_and_credentials_are_write_only(): void
    {
        $headers = $this->apiHeaders();

        $this->getJson('/v1/payment_gateways/drivers', $headers)->assertOk()
            ->assertJsonPath('data.0.id', 'acme')->assertJsonPath('data.0.currencies', ['usd', 'irr'])
            ->assertJsonPath('data.0.minimum_amounts.irr', 10000)
            ->assertJsonPath('data.0.credentials.1', ['name' => 'api_key', 'label' => 'API key', 'secret' => true, 'required' => true, 'help' => null]);

        $created = $this->create()->assertOk()
            ->assertJsonPath('object', 'payment_gateway')->assertJsonPath('livemode', false)
            ->assertJsonPath('credentials', ['api_key' => '••••9876', 'merchant_id' => 'm_42'])
            ->assertJsonPath('webhook_url', url('/webhooks/gateways/'.PaymentGateway::query()->value('id')));
        $id = $created->json('id');

        $this->assertStringStartsWith('pgw_', $id);
        $this->assertStringNotContainsString(self::SECRET, $created->getContent());
        $this->assertStringNotContainsString(self::SECRET, (string) DB::table('payment_gateways')->value('credentials'));
        $this->assertStringNotContainsString(self::SECRET, $this->getJson('/v1/payment_gateways', $headers)->assertJsonCount(1, 'data')->getContent());
        $this->assertSame(self::SECRET, PaymentGateway::query()->find($id)->connection()->credential('api_key'));

        $event = Event::query()->where('type', 'payment_gateway.created')->sole();
        $this->assertArrayNotHasKey('credentials', $event->data);
        $this->assertStringNotContainsString('9876', json_encode($event->data));
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment_gateway.created', 'object_id' => $id]);
    }

    public function test_credentials_are_validated_against_the_driver_definition_and_merged_on_update(): void
    {
        $this->create(['credentials' => ['merchant_id' => 'm_1']])->assertStatus(400)->assertJsonPath('error.param', 'credentials[api_key]');
        $this->create(['credentials' => ['merchant_id' => 'm_1', 'api_key' => 'k', 'password' => 'x']])->assertStatus(400)->assertJsonPath('error.param', 'credentials[password]');
        $this->create(['driver' => 'paypal'])->assertStatus(400);
        $this->create(['currencies' => ['eur']])->assertStatus(400)->assertJsonPath('error.param', 'currencies');

        $first = $this->create(['is_default' => true])->json('id');
        $second = $this->create(['is_default' => true, 'currencies' => ['IRR']])->assertJsonPath('currencies', ['irr'])->json('id');
        $this->assertFalse(PaymentGateway::query()->find($first)->is_default);

        $this->postJson("/v1/payment_gateways/{$second}", ['credentials' => ['webhook_secret' => 'whsec_new_value_1']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('credentials.webhook_secret', '••••ue_1')->assertJsonPath('credentials.api_key', '••••9876');
        $this->postJson("/v1/payment_gateways/{$second}", ['credentials' => ['api_key' => '']], $this->apiHeaders())->assertStatus(400);
        $this->postJson("/v1/payment_gateways/{$second}", ['driver' => 'other'], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'driver');
        $this->postJson("/v1/payment_gateways/{$second}", ['active' => 'false'], $this->apiHeaders())->assertOk()->assertJsonPath('active', false);

        $updated = Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $second)->orderBy('id')->first();
        $this->assertTrue($updated->previous_attributes['credentials_updated']);
        $this->assertStringNotContainsString('whsec_new_value_1', json_encode([$updated->data, $updated->previous_attributes]));
    }

    public function test_scopes_tenancy_and_delete_while_payments_are_in_flight(): void
    {
        $id = $this->create()->json('id');

        $this->getJson('/v1/payment_gateways', $this->restrictedHeaders(['payment_gateways' => 'read']))->assertOk();
        $this->create(headers: $this->restrictedHeaders(['payment_gateways' => 'read']))->assertForbidden();
        $this->getJson('/v1/payment_gateways', $this->restrictedHeaders(['payments' => 'write']))->assertForbidden();
        $this->getJson("/v1/payment_gateways/{$id}", $this->apiHeaders(account: $this->createAccount('Mallory')))->assertNotFound();
        $this->getJson("/v1/payment_gateways/{$id}", $this->apiHeaders(true))->assertNotFound();

        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'acme', 'payment_gateway_id' => $id,
            'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::RequiresAction,
        ]);

        $this->deleteJson("/v1/payment_gateways/{$id}", [], $this->apiHeaders())->assertStatus(409);

        $this->travel(25)->hours();
        $this->deleteJson("/v1/payment_gateways/{$id}", [], $this->apiHeaders())->assertOk()->assertJsonPath('deleted', true);
        $this->assertSame(PaymentStatus::Canceled, $payment->fresh()->status);
        $this->assertTrue(Event::query()->where('type', 'payment_gateway.deleted')->exists());
        $this->getJson("/v1/payment_gateways/{$id}", $this->apiHeaders())->assertNotFound();
    }

    public function test_a_new_default_tells_the_old_one_it_lost_the_flag(): void
    {
        $first = $this->create(['is_default' => true])->json('id');
        $second = $this->create(['name' => 'Second'])->json('id');
        $this->postJson("/v1/payment_gateways/{$second}", ['is_default' => 'true'], $this->apiHeaders())->assertOk()->assertJsonPath('is_default', true);

        $event = Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $first)->sole();
        $this->assertFalse($event->data['is_default']);
        $this->assertSame(['is_default' => true], $event->previous_attributes);
        $this->assertSame($first, AuditLog::query()->where('action', 'payment_gateway.updated')->where('object_id', $first)->sole()->object_id);

        $third = $this->create(['name' => 'Third', 'is_default' => true])->json('id');
        $this->assertSame(1, PaymentGateway::query()->where('is_default', true)->count());
        $this->assertTrue(Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $second)->exists());
        $this->assertNotNull($third);
    }

    public function test_deleting_the_default_promotes_the_only_other_active_connection_of_its_mode(): void
    {
        $default = $this->create(['is_default' => true])->json('id');
        $other = $this->create(['name' => 'Other'])->json('id');
        $inactive = $this->create(['name' => 'Off', 'active' => false])->json('id');
        $this->inMode(true, fn () => PaymentGateway::create(['driver' => 'acme', 'name' => 'Live', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]));

        $this->deleteJson("/v1/payment_gateways/{$default}", [], $this->apiHeaders())->assertOk();

        $this->getJson("/v1/payment_gateways/{$other}", $this->apiHeaders())->assertJsonPath('is_default', true);
        $this->assertSame(['is_default' => false], Event::query()->where('type', 'payment_gateway.updated')->where('object_id', $other)->sole()->previous_attributes);
        $this->assertFalse(PaymentGateway::query()->findOrFail($inactive)->is_default);

        // With two candidates left nobody is promoted.
        $this->postJson("/v1/payment_gateways/{$inactive}", ['active' => true], $this->apiHeaders())->assertOk();
        $this->create(['name' => 'Third']);
        $this->deleteJson("/v1/payment_gateways/{$other}", [], $this->apiHeaders())->assertOk();
        $this->assertSame(0, PaymentGateway::query()->where('is_default', true)->count());
        $this->assertSame(0, $this->inMode(true, fn () => PaymentGateway::query()->where('is_default', true)->count()));
    }

    public function test_a_connection_whose_driver_was_uninstalled_shows_as_unavailable_and_can_be_deleted(): void
    {
        $id = $this->create()->json('id');
        config(['billing.payments.drivers' => []]);

        $this->getJson('/v1/payment_gateways', $this->apiHeaders())->assertOk()->assertJsonPath('data.0.capabilities', [])->assertJsonPath('data.0.webhook_url', null);
        $this->postJson("/v1/payment_gateways/{$id}", ['name' => 'Renamed'], $this->apiHeaders())->assertStatus(409);
        $this->postJson("/webhooks/gateways/{$id}", [])->assertNotFound();
        $this->deleteJson("/v1/payment_gateways/{$id}", [], $this->apiHeaders())->assertOk();
    }
}
