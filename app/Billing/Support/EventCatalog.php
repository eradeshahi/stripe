<?php

namespace App\Billing\Support;

final class EventCatalog
{
    /** @var list<string> */
    public const TYPES = [
        'customer.created', 'customer.updated', 'customer.deleted',
        'customer.discount.created', 'customer.discount.updated', 'customer.discount.deleted',
        'customer.tax_id.created', 'customer.tax_id.deleted',
        'product.created', 'product.updated', 'product.deleted',
        'price.created', 'price.updated', 'price.deleted',
        'coupon.created', 'coupon.updated', 'coupon.deleted',
        'promotion_code.created', 'promotion_code.updated',
        'tax_rate.created', 'tax_rate.updated',
        'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.resumed', 'customer.subscription.trial_will_end',
        'customer.subscription.pending_update_applied', 'customer.subscription.pending_update_expired',
        'tax.settings.updated', 'account.updated',
        'subscription_schedule.created', 'subscription_schedule.updated', 'subscription_schedule.released',
        'subscription_schedule.canceled', 'subscription_schedule.completed', 'subscription_schedule.aborted',
        'subscription_schedule.expiring',
        'invoice.created', 'invoice.updated', 'invoice.finalized', 'invoice.finalization_failed', 'invoice.paid',
        'invoice.payment_succeeded', 'invoice.payment_failed', 'invoice.payment_action_required',
        'invoice.payment_requested', 'invoice.overdue', 'invoice.voided', 'invoice.marked_uncollectible',
        'invoice.sent', 'invoice.upcoming', 'invoice.will_be_due', 'invoice.deleted', 'invoice.overpaid',
        'invoice_payment.paid',
        'invoiceitem.created', 'invoiceitem.updated', 'invoiceitem.deleted',
        'credit_note.created', 'credit_note.updated', 'credit_note.voided',
        'billing.meter.created', 'billing.meter.updated', 'billing.meter.deactivated', 'billing.meter.reactivated',
        'billing.usage_correction.created',
        'billing.dunning_policy.created', 'billing.dunning_policy.updated', 'billing.dunning_policy.deleted',
        'billing.credit_grant.created', 'billing.credit_grant.updated', 'billing.credit_balance_transaction.created',
        'payment.succeeded', 'payment.failed', 'payment.requires_action', 'payment.requires_refund', 'payment.refunded',
        'refund.created', 'refund.updated', 'refund.failed',
        'payment_method.attached', 'payment_method.detached', 'payment_method.updated',
        'payment_gateway.created', 'payment_gateway.updated', 'payment_gateway.deleted',
        'test_helpers.test_clock.created', 'test_helpers.test_clock.advancing', 'test_helpers.test_clock.ready',
        'test_helpers.test_clock.advanced', 'test_helpers.test_clock.deleted', 'test_helpers.test_clock.internal_failure',
        'webhook_endpoint.disabled',
        'reporting.report_run.succeeded', 'reporting.report_run.failed',
        'checkout.session.completed', 'checkout.session.expired', 'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'payment_link.created', 'payment_link.updated',
        'billing_portal.configuration.created', 'billing_portal.configuration.updated', 'billing_portal.session.created',
        'entitlements.active_entitlement_summary.updated',
        'quote.created', 'quote.finalized', 'quote.accepted', 'quote.canceled', 'quote.will_expire',
    ];

    /** Sent only to the endpoint it was requested for, regardless of enabled_events. */
    public const TEST_TYPE = 'test.webhook';

    /** An exact type, "*", or a family wildcard such as "invoice.*". */
    public static function isValidSelector(string $selector): bool
    {
        if ($selector === '*' || in_array($selector, self::TYPES, true)) {
            return true;
        }

        if (! str_ends_with($selector, '.*')) {
            return false;
        }

        $prefix = substr($selector, 0, -1);

        foreach (self::TYPES as $type) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
