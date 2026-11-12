<?php

namespace App\Billing\Payments\Gateways;

enum GatewayCapability: string
{
    /** createPayment() sends the customer to the gateway (GET url or POST form). */
    case Redirect = 'redirect';
    /** The customer comes back to /pay/return/{token}; verifyReturn() confirms the result server-to-server. */
    case ReturnVerify = 'return_verify';
    /** The gateway calls /webhooks/gateways/{pgw_id}; verifyWebhook() authenticates it. */
    case Webhook = 'webhook';
    /** chargeOffSession() charges a saved token without the customer. */
    case OffSession = 'off_session';
    /** refund() issues the refund at the gateway; without it refunds are only recorded. */
    case Refunds = 'refunds';
    /** verifyWebhook() reports refunds made at the gateway (RefundNotice): their status is the gateway's, never changed by hand. */
    case RefundWebhooks = 'refund_webhooks';
    /** registerWebhook() creates the webhook endpoint at the gateway with the connection's own key and fills its credential. */
    case WebhookRegistration = 'webhook_registration';
    /** createSetup() opens a gateway page where the customer saves a method for later (Checkout mode=setup). */
    case Setup = 'setup';
}
