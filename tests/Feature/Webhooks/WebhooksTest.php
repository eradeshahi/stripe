<?php

namespace Tests\Feature\Webhooks;

use App\Billing\Enums\UserRole;
use App\Billing\Jobs\DeliverWebhook;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Services\WebhookSigner;
use App\Billing\Support\DnsResolver;
use App\Billing\Support\EventCatalog;
use App\Billing\Support\SafeWebhookTransport;
use App\Billing\Support\UnsafeWebhookDestination;
use App\Billing\Support\WebhookUrlGuard;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SubscriptionSchedule;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookDeliveryAttempt;
use App\Models\WebhookEndpoint;
use App\Notifications\WebhookEndpointAlert;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhooksTest extends TestCase
{
    private object $dns;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dns = new class implements DnsResolver
        {
            /** @var array<string, list<string>> */
            public array $answers = [];

            public function resolve(string $host): array
            {
                return $this->answers[$host] ?? ['93.184.216.34'];
            }
        };
        $this->app->instance(DnsResolver::class, $this->dns);
    }

    private function endpoint(bool $livemode = false, string $url = 'https://hooks.example.com/billing'): WebhookEndpoint
    {
        return $this->inMode($livemode, fn () => app(WebhookEndpointService::class)->create(['url' => $url, 'enabled_events' => ['*']]));
    }

    private function emit(string $type = 'customer.created', bool $livemode = false): Event
    {
        return $this->inMode($livemode, fn () => app(EventRecorder::class)->record($type, $this->makeCustomer()));
    }

    /** @return list<string> */
    private function signatureValues(Request $request): array
    {
        preg_match_all('/v1=([0-9a-f]{64})/', $request->header('Billing-Signature')[0], $m);

        return $m[1];
    }

    public function test_events_are_signed_delivered_and_secret_is_shown_once(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);

        $created = $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/billing', 'enabled_events' => ['customer.*']], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'enabled')->assertJsonPath('api_version', null);
        $secret = $created->json('secret');
        $endpoint = ['url' => 'https://hooks.example.com/pinned', 'enabled_events' => ['credit_note.*']];
        $this->postJson('/v1/webhook_endpoints', $endpoint + ['api_version' => config('billing.api_version')], $this->apiHeaders())
            ->assertOk()->assertJsonPath('api_version', config('billing.api_version'));
        $this->postJson('/v1/webhook_endpoints', $endpoint + ['api_version' => '2020-08-27'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'api_version');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->getJson('/v1/webhook_endpoints/'.$created->json('id'), $this->apiHeaders())->assertOk()->assertJsonMissingPath('secret');
        $this->assertNotSame($secret, DB::table('webhook_endpoints')->value('secret'));

        $event = $this->emit();
        $this->emit('invoice.paid');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($secret, $event) {
            $body = json_decode($request->body(), true);

            return app(WebhookSigner::class)->verify($request->header('Billing-Signature')[0], $request->body(), $secret)
                && $body['id'] === $event->id && $body['type'] === 'customer.created' && $body['livemode'] === false
                && $body['data']['object']['object'] === 'customer';
        });
        $this->assertSame('succeeded', WebhookDelivery::first()->status);
        $this->assertSame(0, $event->refresh()->pending_webhooks);
    }

    public function test_delivery_refuses_when_event_and_endpoint_tenancy_differ(): void
    {
        Http::fake();
        $endpoint = $this->endpoint();
        $foreign = $this->inMode(false, fn () => Event::create(['type' => 'customer.created', 'object_id' => 'cus_x', 'data' => []]), $this->createAccount());
        $liveEvent = $this->inMode(true, fn () => Event::create(['type' => 'customer.created', 'object_id' => 'cus_x', 'data' => []]));

        foreach ([$foreign, $liveEvent] as $event) {
            $id = 'whd_'.strtolower((string) Str::ulid());
            DB::table('webhook_deliveries')->insert([
                'id' => $id, 'account_id' => $endpoint->account_id, 'livemode' => false, 'webhook_endpoint_id' => $endpoint->id,
                'event_id' => $event->id, 'status' => 'pending', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            DeliverWebhook::dispatchSync($id);

            $delivery = WebhookDelivery::withoutGlobalScopes()->find($id);
            $this->assertSame('failed', $delivery->status);
            $this->assertSame('tenant_mismatch', $delivery->error);
        }

        Http::assertNothingSent();
    }

    public function test_private_destinations_are_refused_at_save_time_and_at_delivery_time(): void
    {
        Http::fake();
        $headers = $this->apiHeaders(true);

        foreach (['http://hooks.example.com/x', 'https://127.0.0.1/x', 'https://localhost/x', 'https://hooks.example.com:22/x', 'https://u:p@hooks.example.com/x', 'https://2130706433/x'] as $url) {
            $this->postJson('/v1/webhook_endpoints', ['url' => $url, 'enabled_events' => ['*']], $headers)
                ->assertStatus(400)->assertJsonPath('error.param', 'url');
        }

        $this->dns->answers['evil.example.com'] = ['93.184.216.34', '10.0.0.5'];
        $this->postJson('/v1/webhook_endpoints', ['url' => 'https://evil.example.com/x', 'enabled_events' => ['*']], $headers)->assertStatus(400);

        // DNS flips to an internal address after the endpoint was accepted.
        $endpoint = $this->endpoint();
        $this->dns->answers['hooks.example.com'] = ['169.254.169.254'];
        $this->emit();

        Http::assertNothingSent();
        $attempt = WebhookDeliveryAttempt::first();
        $this->assertSame('blocked_destination', $attempt->error);
        $this->assertSame('pending', WebhookDelivery::first()->status);

        $options = app(SafeWebhookTransport::class)
            ->requestOptions(['ip' => '93.184.216.34', 'host' => 'hooks.example.com', 'port' => 443, 'scheme' => 'https'], true);
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($options['allow_redirects']);
        $this->assertNotNull($endpoint);
    }

    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'loopback' => ['127.0.0.1', true], 'private 10' => ['10.1.2.3', true], 'private 172' => ['172.16.0.1', true],
            'private 192' => ['192.168.1.1', true], 'metadata' => ['169.254.169.254', true], 'cgnat' => ['100.64.0.1', true],
            'multicast' => ['224.0.0.1', true], 'reserved' => ['240.0.0.1', true], 'this network' => ['0.0.0.0', true],
            'v6 loopback' => ['::1', true], 'v6 ula' => ['fd00:ec2::254', true], 'v6 link-local' => ['fe80::1', true],
            'v4-mapped loopback' => ['::ffff:127.0.0.1', true], '6to4 private' => ['2002:0a00:0001::1', true],
            'public v4' => ['93.184.216.34', false], 'public v6' => ['2606:4700::1111', false], 'v4-mapped public' => ['::ffff:8.8.8.8', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_blocked_address_table(string $ip, bool $blocked): void
    {
        $this->assertSame($blocked, WebhookUrlGuard::isBlockedIp($ip));
    }

    public function test_rotating_the_secret_signs_with_both_secrets_until_the_old_one_expires(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $endpoint = $this->endpoint();
        $old = $endpoint->secret;

        $new = $this->postJson("/v1/webhook_endpoints/{$endpoint->id}/rotate_secret", ['expire_current_secret_in_hours' => 12], $this->apiHeaders())
            ->assertOk()->json('secret');
        $this->assertNotSame($old, $new);

        $this->emit();
        $signer = app(WebhookSigner::class);
        $request = Http::recorded()->last()[0];
        $this->assertCount(2, $this->signatureValues($request));
        $this->assertTrue($signer->verify($request->header('Billing-Signature')[0], $request->body(), $old));
        $this->assertTrue($signer->verify($request->header('Billing-Signature')[0], $request->body(), $new));

        $this->travel(13)->hours();
        $this->emit();
        $request = Http::recorded()->last()[0];
        $this->assertCount(1, $this->signatureValues($request));
        $this->assertFalse($signer->verify($request->header('Billing-Signature')[0], $request->body(), $old, now: now()->getTimestamp()));
        $this->assertTrue($signer->verify($request->header('Billing-Signature')[0], $request->body(), $new, now: now()->getTimestamp()));
    }

    public function test_changing_the_url_regenerates_the_secret_and_validates_the_new_url(): void
    {
        $endpoint = $this->endpoint();
        $headers = $this->apiHeaders();

        $this->postJson("/v1/webhook_endpoints/{$endpoint->id}", ['description' => 'billing'], $headers)
            ->assertOk()->assertJsonMissingPath('secret');

        $changed = $this->postJson("/v1/webhook_endpoints/{$endpoint->id}", ['url' => 'https://other.example.com/hook'], $headers)->assertOk();
        $this->assertStringStartsWith('whsec_', $changed->json('secret'));
        $this->assertNotSame($endpoint->secret, WebhookEndpoint::find($endpoint->id)->secret);

        $this->postJson("/v1/webhook_endpoints/{$endpoint->id}", ['url' => 'https://10.0.0.1/hook'], $headers)->assertStatus(400);
        $this->postJson("/v1/webhook_endpoints/{$endpoint->id}", ['disabled' => 'true'], $headers)->assertOk()->assertJsonPath('status', 'disabled');
    }

    public function test_failures_back_off_for_three_days_then_disable_the_endpoint(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('nope', 500)]);
        Notification::fake();
        $user = fn (UserRole $role, string $email, ?string $account = null) => User::create([
            'name' => 'Dev', 'email' => $email, 'password' => 'secret-pass', 'account_id' => $account ?? $this->billingAccount()->id, 'role' => $role,
        ]);
        $developer = $user(UserRole::Developer, 'dev@example.com');
        $viewer = $user(UserRole::Viewer, 'viewer@example.com');
        $member = $user(UserRole::Owner, 'owner@other.example.com', $this->createAccount()->id);
        $member->memberships()->attach($this->billingAccount()->id, ['role' => UserRole::Admin->value]);
        $endpoint = $this->endpoint(livemode: true);
        $event = $this->emit(livemode: true);

        $delivery = WebhookDelivery::withoutGlobalScopes()->first();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $delivery->next_attempt_at->timestamp, 2);

        for ($i = 0; $i < 40 && ($pending = WebhookDelivery::withoutGlobalScopes()->where('status', 'pending')->first()); $i++) {
            $this->travelTo($pending->next_attempt_at->addSecond());
            $this->artisan('billing:webhooks:dispatch-due');
        }

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame('http_5xx', $delivery->error);
        $this->assertGreaterThan(8, $delivery->attempts);
        $this->assertLessThanOrEqual(80, $delivery->created_at->diffInHours(now()));
        $this->assertSame(0, $event->refresh()->pending_webhooks);

        $endpoint->refresh();
        $this->assertSame('disabled', $endpoint->status);
        $this->assertSame('failing', $endpoint->disabled_reason);
        $this->assertTrue(Event::withoutGlobalScopes()->where('type', 'webhook_endpoint.disabled')->where('object_id', $endpoint->id)->exists());

        $subjects = [];
        Notification::assertSentTo($developer, WebhookEndpointAlert::class, function (WebhookEndpointAlert $alert) use ($developer, &$subjects) {
            $subjects[] = $alert->toMail($developer)->subject;

            return str_contains($alert->toDatabase($developer)['body'], 'https://hooks.example.com/billing (live mode)');
        });
        $this->assertSame(['Webhook endpoint failing - Acme', 'Webhook endpoint disabled - Acme'], $subjects);
        Notification::assertSentToTimes($member, WebhookEndpointAlert::class, 2);
        Notification::assertNotSentTo($viewer, WebhookEndpointAlert::class);
    }

    public function test_events_api_filters_and_resend_and_test_event(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $headers = $this->apiHeaders();
        $endpoint = $this->endpoint();

        $paid = $this->emit('invoice.paid');
        $this->emit('invoice.voided');
        $this->emit('customer.created');

        $this->getJson('/v1/events?type=invoice.*', $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/events?types[]=customer.created&types[]=invoice.paid', $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/events?type=invoice.paid&types[]=x', $headers)->assertStatus(400);
        $this->getJson('/v1/events?created[gte]='.(now()->getTimestamp() + 60), $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/v1/events/{$paid->id}", $headers)->assertOk()
            ->assertJsonPath('object', 'event')->assertJsonPath('request.id', null);
        $this->getJson("/v1/events/{$paid->id}", $this->apiHeaders(account: $this->createAccount()))->assertStatus(404);

        $this->postJson("/v1/events/{$paid->id}/resend", ['webhook_endpoint' => $endpoint->id], $headers)
            ->assertOk()->assertJsonPath('trigger', 'manual');
        $this->postJson("/v1/webhook_endpoints/{$endpoint->id}/test", [], $headers)
            ->assertOk()->assertJsonPath('type', 'test.webhook');

        $list = $this->getJson("/v1/webhook_endpoints/{$endpoint->id}/deliveries?expand[]=data.attempts&event={$paid->id}", $headers)->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame(200, $list->json('data.0.attempts.0.http_status'));

        $delivery = $list->json('data.0.id');
        $this->postJson("/v1/webhook_deliveries/{$delivery}/resend", [], $headers)->assertOk()->assertJsonPath('trigger', 'manual');
        $this->assertSame(3, WebhookDelivery::query()->where('event_id', $paid->id)->count());
    }

    public function test_every_event_carries_a_version_that_rises_per_object(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer(['email' => 'other@example.com']);
        $recorder = app(EventRecorder::class);

        $first = $recorder->record('customer.updated', $customer);
        $second = $recorder->record('customer.updated', $customer);
        $elsewhere = $recorder->record('customer.updated', $other);

        $this->assertSame(1, $second->payload()['object_version'] - $first->payload()['object_version']);
        $this->assertSame($first->payload()['object_version'], $elsewhere->payload()['object_version'], 'each object counts on its own');
        $this->getJson("/v1/events/{$second->id}", $this->apiHeaders())->assertJsonPath('object_version', $second->object_version);
    }

    public function test_prune_keeps_report_events_for_the_report_window_but_drops_their_deliveries(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->endpoint();
        $plain = $this->emit('customer.created');
        $report = $this->emit('customer.subscription.created');
        $failed = $this->emit('invoice.payment_failed');
        $this->assertSame(3, WebhookDelivery::query()->count());

        $this->travel(31)->days();
        $this->artisan('billing:webhooks:prune')->assertSuccessful();

        $this->assertNull(Event::query()->find($plain->id));
        $this->assertNotNull(Event::query()->find($report->id));
        $this->assertNotNull(Event::query()->find($failed->id));
        $this->assertSame(0, WebhookDelivery::query()->count());

        $this->travel(370)->days();
        $this->artisan('billing:webhooks:prune')->assertSuccessful();

        $this->assertSame(0, Event::query()->count());
    }

    public function test_real_transport_sends_a_request_without_option_errors(): void
    {
        config(['billing.webhooks.connect_timeout' => 1, 'billing.webhooks.timeout' => 1]);

        $options = app(SafeWebhookTransport::class)
            ->requestOptions(['ip' => '203.0.113.1', 'host' => 'hooks.example.com', 'port' => 443, 'scheme' => 'https'], true);
        $this->assertSame([CURLOPT_RESOLVE], array_keys($options['curl']));
        $this->assertSame('', $options['proxy']);

        try {
            Http::withOptions($options)->post('https://hooks.example.com/hook');
            $this->fail('A TEST-NET address must not answer.');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('not supported', $e->getMessage());
            $this->assertNotInstanceOf(\InvalidArgumentException::class, $e);
        }
    }

    public function test_private_hosts_stay_blocked_in_production_even_when_the_flag_is_set(): void
    {
        config(['billing.webhooks.allow_private_in_test' => true]);
        $this->app['env'] = 'production';

        $this->expectException(UnsafeWebhookDestination::class);
        (new WebhookUrlGuard($this->dns))->validate('http://169.254.169.254/latest/meta-data', false);
    }

    public function test_every_recorded_event_type_is_in_the_catalog(): void
    {
        $emitted = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/\$this->events->record(?:Snapshot)?\(\s*\'([a-z_.]+)\'/', file_get_contents($file->getPathname()), $m);
            array_push($emitted, ...$m[1]);
        }

        $this->assertGreaterThan(50, count($emitted));
        $this->assertSame([], array_values(array_diff(array_unique($emitted), EventCatalog::TYPES)));
    }

    /** @return array<string, mixed> a finalized send_invoice invoice of 5000 usd */
    private function openInvoice(int $daysUntilDue = 7): array
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer();

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $h)->assertOk();
        $draft = $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => $daysUntilDue,
        ], $h)->assertOk()->json();

        return $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk()->json();
    }

    /** @return list<string> */
    private function typesFor(string $objectId): array
    {
        return Event::query()->where('object_id', $objectId)->orderBy('id')->pluck('type')->all();
    }

    public function test_payments_record_invoice_payment_paid_and_an_overpayment_records_invoice_overpaid(): void
    {
        $h = $this->apiHeaders();
        $invoice = $this->openInvoice();

        $this->postJson("/v1/invoices/{$invoice['id']}/pay", ['payment_reference' => 'bank-1', 'amount' => 2000], $h)->assertOk();
        $this->assertNotContains('invoice.overpaid', $this->typesFor($invoice['id']));

        $this->postJson("/v1/invoices/{$invoice['id']}/pay", ['payment_reference' => 'bank-2', 'amount' => 3500], $h)->assertOk()
            ->assertJsonPath('amount_overpaid', 500);

        $types = $this->typesFor($invoice['id']);
        $this->assertSame(['invoice.paid', 'invoice.overpaid'], array_slice($types, -2));
        $paid = Event::query()->where('type', 'invoice_payment.paid')->orderBy('id')->get();
        $this->assertSame([2000, 3000], $paid->map(fn (Event $e) => $e->data['amount_paid'])->all());
        $this->assertSame('invoice_payment', $paid[0]->data['object']);
        $this->assertSame($invoice['id'], $paid[0]->data['invoice']);
    }

    public function test_invoice_will_be_due_is_sent_once_three_days_before_the_due_date(): void
    {
        $start = CarbonImmutable::now();
        $invoice = $this->openInvoice(daysUntilDue: 5);
        $paid = $this->openInvoice(daysUntilDue: 5);
        $this->postJson("/v1/invoices/{$paid['id']}/pay", ['payment_reference' => 'bank-1'], $this->apiHeaders())->assertOk();

        foreach (['+1 day', '+2 days 12 hours', '+3 days'] as $at) {
            $this->travelTo($start->modify($at));
            app(BillingEngine::class)->run();
        }

        $this->assertSame(1, Event::query()->where('type', 'invoice.will_be_due')->where('object_id', $invoice['id'])->count());
        $this->assertNotContains('invoice.will_be_due', $this->typesFor($paid['id']));
    }

    public function test_subscription_schedule_expiring_is_sent_once_seven_days_before_the_last_phase_ends(): void
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $schedule = $this->postJson('/v1/subscription_schedules', [
            'customer' => $this->makeCustomer()->id,
            'phases' => [['items' => [['price' => $this->makePrice()->id]], 'iterations' => 1]],
            'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]],
        ], $this->apiHeaders())->assertOk()->json('id');

        foreach (['+20 days', '+24 days', '+25 days'] as $at) {
            $this->travelTo($start->modify($at));
            app(BillingEngine::class)->run();
        }

        $this->assertSame(1, Event::query()->where('type', 'subscription_schedule.expiring')->where('object_id', $schedule)->count());
        $this->assertSame($start->addMonth()->getTimestamp(), SubscriptionSchedule::query()->find($schedule)->expiring_notified_for->getTimestamp());
    }

    public function test_api_key_endpoint_changes_are_audited_with_the_key_as_actor(): void
    {
        $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/a', 'enabled_events' => ['*']], $this->apiHeaders())->assertOk();

        $log = AuditLog::withoutGlobalScopes()->where('action', 'webhook_endpoint.created')->firstOrFail();
        $this->assertStringStartsWith('api_key:', $log->user_email);
        $this->assertNull($log->user_id);
        $this->assertNotNull($log->after['api_key_id']);
    }
}
