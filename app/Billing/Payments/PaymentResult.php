<?php

namespace App\Billing\Payments;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\PaymentMethodNotice;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\RefundNotice;

/**
 * What a driver tells us about a payment: synchronously (create, off-session charge, return verification) or
 * from its webhook. Every path ends in PaymentService's settle logic.
 */
final readonly class PaymentResult
{
    /**
     * @param  array<string, mixed>|null  $paymentMethod  a reusable token returned with a successful payment:
     *                                                    {type: card|external, token, card{brand,last4,exp_month,exp_year}, billing_details}
     */
    public function __construct(
        public PaymentStatus $status,
        // The gateway's unique id for this payment (authority, token, session/order id): globally unique per driver.
        public ?string $reference = null,
        public ?PaymentRedirect $redirect = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        // Our own payment id, when the gateway echoes it back (webhooks).
        public ?string $paymentId = null,
        // The gateway's unique id for the callback itself; the replay ledger key.
        public ?string $callbackId = null,
        // What the gateway reports it collected, in our minor units; a mismatch blocks marking the payment paid.
        public ?int $amount = null,
        public ?string $currency = null,
        public ?array $paymentMethod = null,
        // Gateway values to keep on the payment (provider_details), e.g. a bank's verified trace number.
        public ?array $details = null,
        // Refunds the gateway reports for the payment (a webhook about them); such a result never settles the payment.
        public array $refunds = [],
        // A saved method the gateway reports (a webhook about it): mirrored on the customer, no payment changes.
        public ?PaymentMethodNotice $method = null,
        // The gateway customer the payment ran under (Stripe cus_..., PayPal customer id): mapped to the payment's customer.
        public ?string $gatewayCustomer = null,
    ) {}

    public static function paymentMethodDeleted(string $token, string $callbackId): self
    {
        return self::paymentMethod(new PaymentMethodNotice(PaymentMethodNotice::DETACHED, $token), $callbackId);
    }

    public static function paymentMethod(PaymentMethodNotice $notice, string $callbackId): self
    {
        return new self(PaymentStatus::Pending, callbackId: $callbackId, method: $notice);
    }

    /** @param  list<RefundNotice>  $refunds */
    public static function refunded(string $paymentId, string $callbackId, array $refunds): self
    {
        return new self(PaymentStatus::Pending, paymentId: $paymentId, callbackId: $callbackId, refunds: $refunds);
    }

    public static function requiresAction(PaymentRedirect $redirect, ?string $reference = null, ?string $gatewayCustomer = null): self
    {
        return new self(PaymentStatus::RequiresAction, $reference, $redirect, gatewayCustomer: $gatewayCustomer);
    }

    /**
     * @param  array<string, mixed>|null  $paymentMethod
     * @param  array<string, scalar>|null  $details
     */
    public static function succeeded(?string $reference, int $amount, string $currency, ?string $paymentId = null, ?string $callbackId = null, ?array $paymentMethod = null, ?array $details = null, ?string $gatewayCustomer = null): self
    {
        return new self(PaymentStatus::Succeeded, $reference, amount: $amount, currency: strtolower($currency), paymentId: $paymentId, callbackId: $callbackId, paymentMethod: $paymentMethod, details: $details, gatewayCustomer: $gatewayCustomer);
    }

    /** The gateway accepted the payment but has not settled it; a later webhook or return settles it. */
    public static function pending(string $reference): self
    {
        return new self(PaymentStatus::Pending, $reference);
    }

    public static function canceled(?string $reference = null, ?string $paymentId = null, ?string $callbackId = null): self
    {
        return new self(PaymentStatus::Canceled, $reference, paymentId: $paymentId, callbackId: $callbackId);
    }

    public static function failed(string $code, string $message, ?string $reference = null, ?string $paymentId = null, ?string $callbackId = null): self
    {
        return new self(PaymentStatus::Failed, $reference, failureCode: $code, failureMessage: $message, paymentId: $paymentId, callbackId: $callbackId);
    }
}
