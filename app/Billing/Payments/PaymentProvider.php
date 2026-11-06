<?php

namespace App\Billing\Payments;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;

/**
 * The only seam between billing and money movement. Billing never charges anyone itself:
 * it asks a provider, then reacts to the PaymentResult. Swap in an in-house driver later
 * by registering it in PaymentManager; nothing else changes.
 *
 * Drivers are account-agnostic: they never see or choose a tenant. The payment id they echo back
 * is what ties a callback to an account.
 */
interface PaymentProvider
{
    public function name(): string;

    /**
     * Customer-present flow: usually returns RequiresAction with a redirect URL to a payment page.
     *
     * @param  array{return_url?: string}  $options
     */
    public function createPayment(Payment $payment, Invoice $invoice, array $options = []): PaymentResult;

    /**
     * Customer-absent flow used by charge_automatically subscriptions (renewals, dunning retries).
     * $method is the customer's resolved payment method (subscription default, else customer default), if any;
     * its provider_reference is the token the provider charges. Providers that cannot charge it return a Failed result.
     */
    public function chargeOffSession(Payment $payment, Invoice $invoice, ?PaymentMethod $method = null): PaymentResult;

    /** False when chargeOffSession() can never succeed, so renewals rely on merchant payment reports instead. */
    public function supportsOffSession(): bool;

    /** Whether the engine should try chargeOffSession() for this method; false leaves the invoice to merchant payment reports. */
    public function canChargeOffSession(?PaymentMethod $method): bool;

    /**
     * Shared secrets accepted for callback signatures (several while rotating). Empty = callbacks refused.
     *
     * @return list<string>
     */
    public function callbackSecrets(): array;

    /**
     * Source IPs/CIDRs allowed to call back. Empty = no IP restriction (the signature still applies).
     *
     * @return list<string>
     */
    public function allowedIps(): array;

    /**
     * Decode a callback body that CallbackGuard already authenticated.
     */
    public function parseWebhook(Request $request): PaymentResult;
}
