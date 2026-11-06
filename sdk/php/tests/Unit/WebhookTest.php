<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\Exception\InvalidPayloadException;
use BillingPlatform\Sdk\Exception\SignatureVerificationException;
use BillingPlatform\Sdk\Webhook;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_current';

    private const NOW = 1767312000;

    private string $payload = '{"id":"evt_1","object":"event","type":"invoice.paid","data":{"object":{"id":"in_1","object":"invoice"}},"livemode":false}';

    private function assertRejected(string $header, ?string $payload = null, ?int $tolerance = 300, string $secret = self::SECRET): void
    {
        try {
            Webhook::constructEvent($payload ?? $this->payload, $header, $secret, $tolerance, self::NOW);
            $this->fail('the signature was accepted');
        } catch (SignatureVerificationException $e) {
            $this->assertSame($header, $e->getSigHeader());
        }
    }

    public function test_a_valid_signature_returns_the_event(): void
    {
        $header = Webhook::generateHeader($this->payload, self::SECRET, self::NOW);

        $event = Webhook::constructEvent($this->payload, $header, self::SECRET, 300, self::NOW);

        $this->assertSame('invoice.paid', $event->type);
        $this->assertSame('in_1', $event->data->object->id);
    }

    public function test_it_matches_the_platform_scheme_byte_for_byte(): void
    {
        $header = 't='.self::NOW.',v1='.hash_hmac('sha256', self::NOW.'.'.$this->payload, self::SECRET);

        $this->assertTrue(Webhook::verifyHeader($this->payload, $header, self::SECRET, 300, self::NOW));
    }

    public function test_any_of_several_v1_signatures_may_match_during_rotation(): void
    {
        $header = Webhook::generateHeader($this->payload, 'whsec_new', self::NOW, [self::SECRET]);
        $this->assertSame(2, substr_count($header, 'v1='));

        $this->assertSame('evt_1', Webhook::constructEvent($this->payload, $header, self::SECRET, 300, self::NOW)->id);
        $this->assertSame('evt_1', Webhook::constructEvent($this->payload, $header, 'whsec_new', 300, self::NOW)->id);
        $this->assertRejected($header, secret: 'whsec_unrelated');
    }

    public function test_tampering_wrong_secret_and_malformed_headers_are_rejected(): void
    {
        $valid = Webhook::generateHeader($this->payload, self::SECRET, self::NOW);

        $this->assertRejected($valid, str_replace('in_1', 'in_2', $this->payload));
        $this->assertRejected($valid, secret: 'whsec_other');
        $this->assertRejected('');
        $this->assertRejected('v1=abc');
        $this->assertRejected('t='.self::NOW);
        $this->assertRejected('t=abc,v1='.Webhook::sign($this->payload, self::SECRET, self::NOW));
        $this->assertRejected('t='.self::NOW.',v1=');
        $this->assertRejected(preg_replace('/t=\d+/', 't='.(self::NOW + 1), $valid));
    }

    public function test_the_timestamp_must_be_within_the_tolerance_in_both_directions(): void
    {
        $header = fn (int $t) => Webhook::generateHeader($this->payload, self::SECRET, $t);

        Webhook::constructEvent($this->payload, $header(self::NOW - 300), self::SECRET, 300, self::NOW);
        Webhook::constructEvent($this->payload, $header(self::NOW + 300), self::SECRET, 300, self::NOW);
        $this->assertRejected($header(self::NOW - 301));
        $this->assertRejected($header(self::NOW + 301));
        $this->assertRejected($header(self::NOW - 301), tolerance: 300);

        $this->assertSame('evt_1', Webhook::constructEvent($this->payload, $header(self::NOW - 86400), self::SECRET, null, self::NOW)->id);
    }

    public function test_a_signed_body_that_is_not_an_event_is_an_invalid_payload(): void
    {
        foreach (['not json', '[1,2]', '{"foo":"bar"}'] as $body) {
            try {
                Webhook::constructEvent($body, Webhook::generateHeader($body, self::SECRET, self::NOW), self::SECRET, 300, self::NOW);
                $this->fail('accepted');
            } catch (InvalidPayloadException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_an_empty_secret_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Webhook::constructEvent($this->payload, Webhook::generateHeader($this->payload, 'x', self::NOW), '', 300, self::NOW);
    }
}
