<?php

namespace App\Billing\Payments\Gateways;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;

/**
 * What the core asks a driver to collect. Amounts are our integer minor units; convert with GatewayAmount.
 * The payment id is the idempotency key to send to the gateway (a retried start must not open a second charge).
 */
final readonly class PaymentRequest
{
    public function __construct(
        public Payment $payment,
        public Invoice $invoice,
        public int $amount,
        public string $currency,
        public string $description,
        // Customer present: where the gateway must send the customer back. For return_verify drivers this is our
        // /pay/return/{token}; otherwise the final destination. Null for off-session charges.
        public ?string $returnUrl = null,
        // Where to send a customer who abandons at the gateway (the final destination; nothing to verify).
        public ?string $cancelUrl = null,
        public ?string $customerEmail = null,
        public ?string $customerName = null,
        public ?string $customerPhone = null,
    ) {}

    public static function for(Payment $payment, Invoice $invoice, ?string $returnUrl = null, ?string $cancelUrl = null): self
    {
        $customer = Customer::withTrashed()->find($invoice->customer_id);

        return new self(
            payment: $payment,
            invoice: $invoice,
            amount: $payment->amount,
            currency: $payment->currency,
            description: $invoice->number ? "Invoice {$invoice->number}" : "Invoice {$invoice->id}",
            returnUrl: $returnUrl,
            cancelUrl: $cancelUrl,
            customerEmail: $invoice->customer_email ?? $customer?->email,
            customerName: $invoice->customer_name ?? $customer?->name,
            customerPhone: $invoice->customer_phone ?? $customer?->phone,
        );
    }

    public function idempotencyKey(): string
    {
        return $this->payment->id;
    }
}
