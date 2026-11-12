<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\PaymentResult;
use App\Models\CheckoutSession;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;

/**
 * The only seam between billing and money movement. A driver is built for one connection (constructor argument
 * GatewayConnection: credentials + livemode) and never chooses a tenant. Register it by key in
 * config('billing.payments.drivers'); extend AbstractGatewayDriver to get "unsupported" defaults.
 *
 * Rules: base URLs are fixed by the driver (sandbox when ! $connection->livemode); talk HTTP through Laravel's Http
 * client; never log credentials; a currency the definition does not list is never sent (the core checks it first).
 */
interface GatewayDriver
{
    public static function definition(): GatewayDefinition;

    /** Customer present: open the payment at the gateway and return requiresAction($redirect, $reference), or failed(). */
    public function createPayment(PaymentRequest $request): PaymentResult;

    /**
     * return_verify: the customer came back to /pay/return/{token} (GET query or POST form in $request). Confirm the
     * outcome server-to-server; browser values only identify what to verify. Must be idempotent (a second call for
     * a payment the gateway already verified reports the same success).
     */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult;

    /**
     * return_verify: values of the return that a later lookupPayment() needs (SEP RefNum, trace number). Stored on the
     * payment (provider_details) before verifyReturn() runs, so a verify that times out can be retried. Not trusted:
     * they only name what to ask the gateway.
     *
     * @return array<string, scalar>
     */
    public function returnDetails(Payment $payment, Request $request): array;

    /**
     * Reconciliation (billing:payments:reconcile): ask the gateway server-to-server, without the customer, for the
     * outcome of a payment still open on our side. Completes it at the gateway (verify, capture) exactly as
     * verifyReturn() would, never opens anything new. null (or pending) = nothing decided yet.
     */
    public function lookupPayment(Payment $payment): ?PaymentResult;

    /**
     * webhook: authenticate with the connection's credentials (throw GatewayException::invalidSignature()) and map
     * the event to a PaymentResult with reference or paymentId and a callbackId; null = not a payment event (ignored, 200).
     */
    public function verifyWebhook(Request $request): ?PaymentResult;

    /** off_session: whether chargeOffSession() may be tried for this saved method of this connection. */
    public function canChargeOffSession(?PaymentMethod $method): bool;

    /** off_session: charge $method->provider_reference without the customer; requires_action is not allowed here. */
    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult;

    /** refunds: issue a refund of $amount (our minor units) for a succeeded payment. */
    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult;

    /**
     * webhook_registration: create the endpoint for $url at the gateway, after removing $replaces and any endpoint
     * already pointing at $url (their secrets cannot be read back). Throws GatewayException::registrationFailed().
     */
    public function registerWebhook(string $url, ?string $replaces = null): WebhookRegistration;

    /** webhook_registration: delete endpoint $id at the gateway; one that is already gone is not an error. */
    public function removeWebhook(string $id): void;

    /** setup: open the gateway's save-a-method page; requiresAction($redirect, $sessionReference, $gatewayCustomer) or failed(). */
    public function createSetup(SetupRequest $request): PaymentResult;

    /** setup: the customer came back; ask the gateway whether the session saved a method (null = not yet). */
    public function verifySetup(CheckoutSession $session): ?PaymentMethodNotice;

    /** setup: close the gateway's page so nothing can be saved through it any more; throws when it already saved one. */
    public function expireSetup(CheckoutSession $session): void;
}
