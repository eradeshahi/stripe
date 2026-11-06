<?php

namespace App\Billing\Payments;

use App\Billing\Exceptions\BillingException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Authenticates inbound provider callbacks: optional IP allowlist, then
 * X-Signature = hex(hmac_sha256("<X-Timestamp>.<raw body>", secret)) with a bounded clock skew.
 */
final class CallbackGuard
{
    public function __construct(private readonly int $toleranceSeconds = 300) {}

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * @param  list<string>  $secrets  several while rotating; empty = callbacks refused
     * @param  list<string>  $ips  source IPs/CIDRs allowed; empty = no IP restriction
     */
    public function assertTrusted(Request $request, array $secrets, array $ips = []): void
    {
        if ($ips !== [] && ! IpUtils::checkIp((string) $request->ip(), $ips)) {
            throw $this->reject('This source is not allowed to send callbacks.', 403, 'ip_not_allowed');
        }

        $timestamp = (string) $request->header('X-Timestamp');
        $signature = strtolower(trim((string) $request->header('X-Signature')));

        if ($secrets === [] || $signature === '' || ! ctype_digit($timestamp)) {
            throw $this->reject('Missing or invalid callback signature.', 401, 'invalid_signature');
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > $this->toleranceSeconds) {
            throw $this->reject('Callback timestamp is outside the tolerance window.', 401, 'timestamp_out_of_tolerance');
        }

        foreach ($secrets as $secret) {
            if (hash_equals(self::sign($request->getContent(), $secret, (int) $timestamp), $signature)) {
                return;
            }
        }

        throw $this->reject('Missing or invalid callback signature.', 401, 'invalid_signature');
    }

    private function reject(string $message, int $status, string $code): BillingException
    {
        return new BillingException($message, 'authentication_error', status: $status, errorCode: $code);
    }
}
