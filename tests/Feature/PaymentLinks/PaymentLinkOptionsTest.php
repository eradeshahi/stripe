<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Enums\UserRole;
use App\Billing\Services\CheckoutService;
use App\Filament\Resources\PaymentLinks\Pages\ManagePaymentLinks;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentLink;
use App\Models\Subscription;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentLinkOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    /** @param  array<string, mixed>  $params */
    private function createLink(array $params = [])
    {
        return $this->postJson('/v1/payment_links', $params + ['line_items' => [['price' => $this->makePrice()->id]]], $this->apiHeaders());
    }

    private function openSession(PaymentLink|string $link): string
    {
        $url = $link instanceof PaymentLink ? $link->url() : $link;

        return basename(parse_url($this->get($url)->assertRedirect()->headers->get('Location'), PHP_URL_PATH));
    }

    public function test_completed_sessions_limit_stops_the_link_and_shows_the_inactive_message(): void
    {
        $id = $this->createLink(['restrictions' => ['completed_sessions' => ['limit' => 1]], 'inactive_message' => 'Sold out <b>sorry</b>'])
            ->assertOk()
            ->assertJsonPath('restrictions.completed_sessions.limit', 1)
            ->assertJsonPath('restrictions.completed_sessions.count', 0)
            ->assertJsonPath('inactive_message', 'Sold out <b>sorry</b>')
            ->json('id');
        $link = PaymentLink::query()->findOrFail($id);

        $first = $this->openSession($link);
        $second = $this->openSession($link);

        $this->post("/c/pay/{$first}", ['email' => 'a@example.com'])->assertRedirect();
        $this->assertSame(1, $link->refresh()->completed_sessions_count);

        // The session opened before the limit was hit can no longer complete.
        $this->post("/c/pay/{$second}", ['email' => 'b@example.com'])->assertStatus(410)->assertSee('Sold out &lt;b&gt;sorry&lt;/b&gt;', false);
        $this->assertSame(1, Subscription::query()->count());
        $this->assertSame(1, $link->refresh()->completed_sessions_count);

        $this->get($link->url())->assertStatus(410)->assertSee('Sold out &lt;b&gt;sorry&lt;/b&gt;', false);
        $this->getJson("/v1/payment_links/{$id}", $this->apiHeaders())->assertJsonPath('restrictions.completed_sessions.count', 1)->assertJsonPath('active', true);

        // Raising the limit reopens the link, an empty string removes it.
        $this->postJson("/v1/payment_links/{$id}", ['restrictions' => ['completed_sessions' => ['limit' => 2]]], $this->apiHeaders())->assertOk();
        $this->get($link->url())->assertRedirect();
        $this->postJson("/v1/payment_links/{$id}", ['restrictions' => ['completed_sessions' => ['limit' => '']]], $this->apiHeaders())
            ->assertOk()->assertJsonPath('restrictions', null);
    }

    public function test_the_default_message_shows_when_no_inactive_message_is_set_and_validation_applies(): void
    {
        $id = $this->createLink(['active' => false])->assertOk()->assertJsonPath('inactive_message', null)->json('id');
        $this->get(PaymentLink::query()->findOrFail($id)->url())->assertStatus(410)->assertSee('This payment link is no longer available.');

        $this->createLink(['restrictions' => ['completed_sessions' => ['limit' => 0]]])->assertStatus(400);
        $this->createLink(['inactive_message' => str_repeat('x', 501)])->assertStatus(400);
        $this->postJson("/v1/payment_links/{$id}", ['inactive_message' => 'Back soon'], $this->apiHeaders())->assertJsonPath('inactive_message', 'Back soon');
        $this->postJson("/v1/payment_links/{$id}", ['inactive_message' => ''], $this->apiHeaders())->assertJsonPath('inactive_message', null);
    }

    public function test_custom_text_renders_escaped_and_unsupported_parts_are_refused(): void
    {
        $id = $this->createLink(['custom_text' => ['submit' => ['message' => 'Pay <script>alert(1)</script> now'], 'after_submit' => ['message' => 'Receipt by email']]])
            ->assertOk()
            ->assertJsonPath('custom_text.submit.message', 'Pay <script>alert(1)</script> now')
            ->assertJsonPath('custom_text.shipping_address', null)
            ->json('id');
        $link = PaymentLink::query()->findOrFail($id);

        $token = $this->openSession($link);
        $this->get("/c/pay/{$token}")->assertOk()
            ->assertSee('Pay &lt;script&gt;alert(1)&lt;/script&gt; now', false)->assertDontSee('<script>alert(1)', false)->assertSee('Receipt by email');
        $this->getJson('/v1/checkout/sessions/'.CheckoutSession::query()->latest('id')->firstOrFail()->id, $this->apiHeaders())
            ->assertJsonPath('custom_text.after_submit.message', 'Receipt by email');

        // Merges per part; an empty message or string removes a part.
        $this->postJson("/v1/payment_links/{$id}", ['custom_text' => ['submit' => ['message' => ''], 'after_submit' => ['message' => 'Thanks']]], $this->apiHeaders())
            ->assertJsonPath('custom_text.submit', null)->assertJsonPath('custom_text.after_submit.message', 'Thanks');
        $this->postJson("/v1/payment_links/{$id}", ['custom_text' => ['after_submit' => '']], $this->apiHeaders())->assertJsonPath('custom_text.after_submit', null);

        $this->createLink(['custom_text' => ['submit' => ['message' => str_repeat('x', 1201)]]])->assertStatus(400);
        $this->createLink(['custom_text' => ['shipping_address' => ['message' => 'x']]])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported');
        $this->createLink(['custom_text' => ['terms_of_service_acceptance' => ['message' => 'x']]])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported');
        $this->createLink(['custom_text' => ['nope' => ['message' => 'x']]])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
    }

    public function test_phone_number_collection_is_required_on_the_page_and_stored(): void
    {
        $id = $this->createLink(['phone_number_collection' => ['enabled' => true]])->assertOk()->assertJsonPath('phone_number_collection.enabled', true)->json('id');
        $token = $this->openSession(PaymentLink::query()->findOrFail($id));

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('name="phone"', false);
        $this->post("/c/pay/{$token}", ['email' => 'a@example.com'])->assertRedirect("/c/pay/{$token}");
        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'phone' => 'call me'])->assertRedirect("/c/pay/{$token}");
        $this->assertSame(0, Customer::query()->count());

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'phone' => '+98 21 5551234'])->assertRedirect();

        $this->assertSame('+98 21 5551234', Customer::query()->sole()->phone);
        $session = CheckoutSession::query()->sole();
        $this->getJson("/v1/checkout/sessions/{$session->id}", $this->apiHeaders())
            ->assertJsonPath('customer_details.phone', '+98 21 5551234')
            ->assertJsonPath('phone_number_collection.enabled', true);

        $off = $this->createLink()->assertOk()->assertJsonPath('phone_number_collection.enabled', false)->json('id');
        $this->get('/c/pay/'.$this->openSession(PaymentLink::query()->findOrFail($off)))->assertDontSee('name="phone"', false);
    }

    public function test_an_open_session_shows_the_estimated_tax_that_completion_confirms(): void
    {
        TaxRegistration::create(['country' => 'IR', 'state' => null, 'active_from' => now()->subDay()]);
        TaxRule::create(['country' => 'IR', 'state' => null, 'percentage' => '10', 'display_name' => 'VAT', 'tax_type' => 'vat', 'active' => true]);
        $price = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => 5000]);
        $buyer = $this->makeCustomer(['address' => ['country' => 'IR', 'city' => 'Tehran', 'line1' => 'Valiasr 1']]);

        $params = ['mode' => 'payment', 'success_url' => 'https://shop.example.com/done', 'line_items' => [['price' => $price->id, 'quantity' => 2]], 'automatic_tax' => ['enabled' => true]];
        $id = $this->postJson('/v1/checkout/sessions', $params + ['customer' => $buyer->id], $this->apiHeaders())->assertOk()
            ->assertJsonPath('amount_subtotal', 10000)
            ->assertJsonPath('total_details.amount_tax', 1000)
            ->assertJsonPath('amount_total', 11000)
            ->json('id');
        $session = CheckoutSession::query()->findOrFail($id);
        $this->getJson("/v1/checkout/sessions/{$id}/line_items", $this->apiHeaders())->assertJsonPath('data.0.amount_tax', 1000)->assertJsonPath('data.0.amount_total', 11000);
        $this->get('/c/pay/'.$session->secret)->assertOk()->assertSee('Estimated tax')->assertSee('110.00');

        $this->post('/c/pay/'.$session->secret, [])->assertRedirect();
        $this->assertSame([10000, 1000, 11000], [Invoice::query()->sole()->subtotal, Invoice::query()->sole()->tax, Invoice::query()->sole()->total]);
        $this->getJson("/v1/checkout/sessions/{$id}", $this->apiHeaders())->assertJsonPath('total_details.amount_tax', 1000)->assertJsonPath('amount_total', 11000);

        // Inclusive prices keep their total; a coupon is taxed after the discount; a guest has no location yet.
        $inclusive = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => 11000, 'tax_behavior' => 'inclusive']);
        $this->postJson('/v1/checkout/sessions', ['line_items' => [['price' => $inclusive->id]]] + $params + ['customer' => $buyer->id], $this->apiHeaders())
            ->assertJsonPath('total_details.amount_tax', 1000)->assertJsonPath('amount_total', 11000);
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'once'], $this->apiHeaders())->json('id');
        $this->postJson('/v1/checkout/sessions', ['discounts' => [['coupon' => $coupon]]] + $params + ['customer' => $buyer->id], $this->apiHeaders())
            ->assertJsonPath('total_details.amount_discount', 5000)->assertJsonPath('total_details.amount_tax', 500)->assertJsonPath('amount_total', 5500);
        $this->postJson('/v1/checkout/sessions', $params, $this->apiHeaders())
            ->assertJsonPath('total_details.amount_tax', 0)->assertJsonPath('amount_total', 10000);
    }

    public function test_the_dashboard_form_sets_the_new_options(): void
    {
        $user = User::create(['name' => 'Tester', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]);
        $this->actingAs($user);
        $price = $this->makePrice();

        Livewire::test(ManagePaymentLinks::class)
            ->mountAction('create')
            ->fillForm([
                'line_items' => [['price' => $price->id, 'quantity' => 1]],
                'phone_number_collection' => true,
                'completed_sessions_limit' => 5,
                'inactive_message' => 'Closed',
                'custom_text_submit' => 'Cancel anytime',
                'after_completion_type' => 'hosted_confirmation',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $link = PaymentLink::query()->sole();
        $this->assertSame([true, 5, 'Closed', ['submit' => ['message' => 'Cancel anytime']]], [$link->phone_number_collection, $link->completed_sessions_limit, $link->inactive_message, $link->custom_text]);
        Livewire::test(ManagePaymentLinks::class)->assertCanSeeTableRecords([$link])->assertSee('0 / 5');
    }
}
