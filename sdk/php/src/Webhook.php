<?php

namespace BillingPlatform\Sdk;

use BillingPlatform\Sdk\Exception\InvalidPayloadException;
use BillingPlatform\Sdk\Exception\SignatureVerificationException;
use InvalidArgumentException;

/**
 * Verifies the `Billing-Signature` header of outbound webhooks:
 * `t=<unix>,v1=<hex hmac_sha256("<t>.<raw body>", whsec_...)>[,v1=<previous secret>]`.
 * During a secret rotation the header carries one v1 per active secret; any match is enough.
 */
final class Webhook
{
    public const DEFAULT_TOLERANCE = 300;

    /**
     * @param  string  $payload  the raw request body, exactly as received
     * @param  int|null  $tolerance  maximum clock skew in seconds; null skips the timestamp check
     *
     * @throws SignatureVerificationException
     * @throws InvalidPayloadException
     */
    public static function constructEvent(string $payload, string $header, string $secret, ?int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): BillingObject
    {
        self::verifyHeader($payload, $header, $secret, $tolerance, $now);

        $data = json_decode($payload);

        if (! $data instanceof \stdClass || ! isset($data->id, $data->type)) {
            throw new InvalidPayloadException('The webhook body is not a valid event.');
        }

        return BillingObject::constructFromJson($data);
    }

    /** @throws SignatureVerificationException */
    public static function verifyHeader(string $payload, string $header, string $secret, ?int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): true
    {
        if ($secret === '') {
            throw new InvalidArgumentException('The webhook secret must not be empty.');
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $item) {
            [$key, $value] = array_pad(explode('=', trim($item), 2), 2, '');

            if ($key === 't') {
                $timestamp = ctype_digit($value) ? (int) $value : null;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new SignatureVerificationException('The Billing-Signature header has no timestamp or no v1 signature.', $header, $payload);
        }

        if ($tolerance !== null && abs(($now ?? time()) - $timestamp) > $tolerance) {
            throw new SignatureVerificationException('The timestamp is outside the tolerance zone.', $header, $payload);
        }

        $expected = self::sign($payload, $secret, $timestamp);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        throw new SignatureVerificationException('No v1 signature matches the expected signature for this payload.', $header, $payload);
    }

    public static function sign(string $payload, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    /**
     * Build a header the way the platform does (for tests of your own receiver).
     *
     * @param  list<string>  $previousSecrets  secrets still valid during a rotation, each adds another v1
     */
    public static function generateHeader(string $payload, string $secret, ?int $timestamp = null, array $previousSecrets = []): string
    {
        $timestamp ??= time();
        $parts = ["t={$timestamp}"];

        foreach ([$secret, ...$previousSecrets] as $key) {
            $parts[] = 'v1='.self::sign($payload, $key, $timestamp);
        }

        return implode(',', $parts);
    }
}
