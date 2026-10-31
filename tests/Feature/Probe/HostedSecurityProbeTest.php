<?php

namespace Tests\Feature\Probe;

use Tests\TestCase;

class HostedSecurityProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    private function checkoutUrl(array $params = []): string
    {
        return $this->postJson('/v1/checkout/sessions', $params + [
            'mode' => 'subscription',
            'line_items' => [['price' => $this->makePrice()->id, 'quantity' => 1]],
            'success_url' => 'https://shop.example.com/done',
        ], $this->apiHeaders())->assertOk()->json('url');
    }

    private function portalCookie(): string
    {
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer);
        $url = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id], $this->apiHeaders())->assertOk()->json('url');

        return $this->get($url)->assertRedirect()->getCookie('portal_session')->getValue();
    }

    public function test_hosted_checkout_and_portal_pages_forbid_framing(): void
    {
        $pages = [
            $this->get($this->checkoutUrl())->assertOk(),
            $this->withCookie('portal_session', $this->portalCookie())->get('/portal')->assertOk(),
        ];

        foreach ($pages as $page) {
            $csp = (string) $page->headers->get('Content-Security-Policy');
            $this->assertTrue(
                in_array(strtoupper((string) $page->headers->get('X-Frame-Options')), ['DENY', 'SAMEORIGIN'], true) || str_contains($csp, 'frame-ancestors'),
                'Hosted page can be framed by any site (clickjacking).',
            );
        }
    }

    public function test_checkout_submit_with_array_promotion_code_is_a_form_error_not_a_500(): void
    {
        $url = $this->checkoutUrl(['allow_promotion_codes' => true]);

        $this->post($url, ['email' => 'a@example.com', 'promotion_code' => ['x']])->assertRedirect($url);
    }

    public function test_portal_page_for_a_foreign_subscription_renders_html_not_the_api_json_envelope(): void
    {
        $foreign = $this->makeSubscription($this->makeCustomer());

        $response = $this->withCookie('portal_session', $this->portalCookie())->get("/portal/subscriptions/{$foreign->id}/cancel");

        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
    }
}
