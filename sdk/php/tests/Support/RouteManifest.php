<?php

namespace BillingPlatform\Sdk\Tests\Support;

use BillingPlatform\Sdk\BillingClient;

/**
 * Every API operation the SDK wraps: [HTTP method, concrete path, call]. The SDK tests assert each call sends
 * exactly that request; the app's route parity test asserts the list matches the real /v1 routes.
 */
final class RouteManifest
{
    /** @return list<array{0: string, 1: string, 2: callable(BillingClient): mixed}> */
    public static function cases(): array
    {
        return [
            // customers
            ['GET', '/v1/customers', fn ($c) => $c->customers->all()],
            ['GET', '/v1/customers/search', fn ($c) => $c->customers->search(['query' => "email:'a@b.c'"])],
            ['GET', '/v1/customers/cus_1', fn ($c) => $c->customers->retrieve('cus_1')],
            ['POST', '/v1/customers', fn ($c) => $c->customers->create(['email' => 'a@b.c'])],
            ['POST', '/v1/customers/cus_1', fn ($c) => $c->customers->update('cus_1', ['name' => 'N'])],
            ['DELETE', '/v1/customers/cus_1', fn ($c) => $c->customers->delete('cus_1')],
            ['DELETE', '/v1/customers/cus_1/discount', fn ($c) => $c->customers->deleteDiscount('cus_1')],
            ['GET', '/v1/customers/cus_1/balance_transactions', fn ($c) => $c->customers->allBalanceTransactions('cus_1')],
            ['GET', '/v1/customers/cus_1/balance_transactions/cbtxn_1', fn ($c) => $c->customers->retrieveBalanceTransaction('cus_1', 'cbtxn_1')],
            ['POST', '/v1/customers/cus_1/balance_transactions', fn ($c) => $c->customers->createBalanceTransaction('cus_1', ['amount' => -500, 'currency' => 'usd'])],
            ['POST', '/v1/customers/cus_1/balance_transactions/cbtxn_1', fn ($c) => $c->customers->updateBalanceTransaction('cus_1', 'cbtxn_1', ['description' => 'd'])],
            ['GET', '/v1/customers/cus_1/tax_ids', fn ($c) => $c->customers->allTaxIds('cus_1')],
            ['GET', '/v1/customers/cus_1/tax_ids/txi_1', fn ($c) => $c->customers->retrieveTaxId('cus_1', 'txi_1')],
            ['POST', '/v1/customers/cus_1/tax_ids', fn ($c) => $c->customers->createTaxId('cus_1', ['type' => 'eu_vat', 'value' => 'DE1'])],
            ['DELETE', '/v1/customers/cus_1/tax_ids/txi_1', fn ($c) => $c->customers->deleteTaxId('cus_1', 'txi_1')],

            // catalog
            ['GET', '/v1/products', fn ($c) => $c->products->all()],
            ['GET', '/v1/products/search', fn ($c) => $c->products->search(['query' => 'active:\'true\''])],
            ['GET', '/v1/products/prod_1', fn ($c) => $c->products->retrieve('prod_1')],
            ['POST', '/v1/products', fn ($c) => $c->products->create(['name' => 'Pro'])],
            ['POST', '/v1/products/prod_1', fn ($c) => $c->products->update('prod_1', ['active' => false])],
            ['DELETE', '/v1/products/prod_1', fn ($c) => $c->products->delete('prod_1')],
            ['GET', '/v1/prices', fn ($c) => $c->prices->all()],
            ['GET', '/v1/prices/search', fn ($c) => $c->prices->search(['query' => 'active:\'true\''])],
            ['GET', '/v1/prices/price_1', fn ($c) => $c->prices->retrieve('price_1')],
            ['POST', '/v1/prices', fn ($c) => $c->prices->create(['product' => 'prod_1', 'currency' => 'usd', 'unit_amount' => 1000])],
            ['POST', '/v1/prices/price_1', fn ($c) => $c->prices->update('price_1', ['active' => false])],
            ['GET', '/v1/tax_rates', fn ($c) => $c->taxRates->all()],
            ['GET', '/v1/tax_rates/txr_1', fn ($c) => $c->taxRates->retrieve('txr_1')],
            ['POST', '/v1/tax_rates', fn ($c) => $c->taxRates->create(['display_name' => 'VAT', 'percentage' => 19, 'inclusive' => false])],
            ['POST', '/v1/tax_rates/txr_1', fn ($c) => $c->taxRates->update('txr_1', ['active' => false])],

            // discounts
            ['GET', '/v1/coupons', fn ($c) => $c->coupons->all()],
            ['GET', '/v1/coupons/LAUNCH10', fn ($c) => $c->coupons->retrieve('LAUNCH10')],
            ['POST', '/v1/coupons', fn ($c) => $c->coupons->create(['percent_off' => 10, 'duration' => 'once'])],
            ['POST', '/v1/coupons/LAUNCH10', fn ($c) => $c->coupons->update('LAUNCH10', ['name' => 'n'])],
            ['DELETE', '/v1/coupons/LAUNCH10', fn ($c) => $c->coupons->delete('LAUNCH10')],
            ['GET', '/v1/promotion_codes', fn ($c) => $c->promotionCodes->all()],
            ['GET', '/v1/promotion_codes/promo_1', fn ($c) => $c->promotionCodes->retrieve('promo_1')],
            ['POST', '/v1/promotion_codes', fn ($c) => $c->promotionCodes->create(['coupon' => 'LAUNCH10'])],
            ['POST', '/v1/promotion_codes/promo_1', fn ($c) => $c->promotionCodes->update('promo_1', ['active' => false])],

            // subscriptions
            ['GET', '/v1/subscriptions', fn ($c) => $c->subscriptions->all()],
            ['GET', '/v1/subscriptions/search', fn ($c) => $c->subscriptions->search(['query' => "status:'active'"])],
            ['GET', '/v1/subscriptions/sub_1', fn ($c) => $c->subscriptions->retrieve('sub_1')],
            ['POST', '/v1/subscriptions', fn ($c) => $c->subscriptions->create(['customer' => 'cus_1', 'items' => [['price' => 'price_1']]])],
            ['POST', '/v1/subscriptions/sub_1', fn ($c) => $c->subscriptions->update('sub_1', ['cancel_at_period_end' => true])],
            ['DELETE', '/v1/subscriptions/sub_1', fn ($c) => $c->subscriptions->cancel('sub_1', ['invoice_now' => true])],
            ['POST', '/v1/subscriptions/sub_1/pause', fn ($c) => $c->subscriptions->pause('sub_1')],
            ['POST', '/v1/subscriptions/sub_1/resume', fn ($c) => $c->subscriptions->resume('sub_1')],
            ['DELETE', '/v1/subscriptions/sub_1/discount', fn ($c) => $c->subscriptions->deleteDiscount('sub_1')],
            ['GET', '/v1/subscription_items', fn ($c) => $c->subscriptionItems->all(['subscription' => 'sub_1'])],
            ['GET', '/v1/subscription_items/si_1', fn ($c) => $c->subscriptionItems->retrieve('si_1')],
            ['POST', '/v1/subscription_items', fn ($c) => $c->subscriptionItems->create(['subscription' => 'sub_1', 'price' => 'price_1'])],
            ['POST', '/v1/subscription_items/si_1', fn ($c) => $c->subscriptionItems->update('si_1', ['quantity' => 3])],
            ['DELETE', '/v1/subscription_items/si_1', fn ($c) => $c->subscriptionItems->delete('si_1')],
            ['POST', '/v1/subscription_items/si_1/usage_records', fn ($c) => $c->subscriptionItems->createUsageRecord('si_1', ['quantity' => 5])],
            ['GET', '/v1/subscription_items/si_1/usage_record_summaries', fn ($c) => $c->subscriptionItems->allUsageRecordSummaries('si_1')],
            ['GET', '/v1/subscription_schedules', fn ($c) => $c->subscriptionSchedules->all()],
            ['GET', '/v1/subscription_schedules/sub_sched_1', fn ($c) => $c->subscriptionSchedules->retrieve('sub_sched_1')],
            ['POST', '/v1/subscription_schedules', fn ($c) => $c->subscriptionSchedules->create(['customer' => 'cus_1'])],
            ['POST', '/v1/subscription_schedules/sub_sched_1', fn ($c) => $c->subscriptionSchedules->update('sub_sched_1', ['end_behavior' => 'cancel'])],
            ['POST', '/v1/subscription_schedules/sub_sched_1/release', fn ($c) => $c->subscriptionSchedules->release('sub_sched_1')],
            ['POST', '/v1/subscription_schedules/sub_sched_1/cancel', fn ($c) => $c->subscriptionSchedules->cancel('sub_sched_1')],

            // invoicing
            ['GET', '/v1/invoices', fn ($c) => $c->invoices->all()],
            ['GET', '/v1/invoices/search', fn ($c) => $c->invoices->search(['query' => "status:'open'"])],
            ['GET', '/v1/invoices/upcoming', fn ($c) => $c->invoices->upcoming(['customer' => 'cus_1'])],
            ['POST', '/v1/invoices/create_preview', fn ($c) => $c->invoices->createPreview(['customer' => 'cus_1'])],
            ['GET', '/v1/invoices/in_1', fn ($c) => $c->invoices->retrieve('in_1')],
            ['POST', '/v1/invoices', fn ($c) => $c->invoices->create(['customer' => 'cus_1'])],
            ['POST', '/v1/invoices/in_1', fn ($c) => $c->invoices->update('in_1', ['description' => 'd'])],
            ['DELETE', '/v1/invoices/in_1', fn ($c) => $c->invoices->delete('in_1')],
            ['POST', '/v1/invoices/in_1/finalize', fn ($c) => $c->invoices->finalize('in_1')],
            ['POST', '/v1/invoices/in_1/pay', fn ($c) => $c->invoices->pay('in_1', ['payment_reference' => 'ch_1'])],
            ['POST', '/v1/invoices/in_1/payment_failed', fn ($c) => $c->invoices->paymentFailed('in_1', ['failure_code' => 'card_declined'])],
            ['POST', '/v1/invoices/in_1/request_payment', fn ($c) => $c->invoices->requestPayment('in_1')],
            ['POST', '/v1/invoices/in_1/send', fn ($c) => $c->invoices->send('in_1')],
            ['POST', '/v1/invoices/in_1/void', fn ($c) => $c->invoices->void('in_1')],
            ['POST', '/v1/invoices/in_1/mark_uncollectible', fn ($c) => $c->invoices->markUncollectible('in_1')],
            ['GET', '/v1/invoices/in_1/lines', fn ($c) => $c->invoices->allLines('in_1')],
            ['POST', '/v1/invoices/in_1/lines/il_1', fn ($c) => $c->invoices->updateLine('in_1', 'il_1', ['quantity' => 2])],
            ['POST', '/v1/invoices/in_1/add_lines', fn ($c) => $c->invoices->addLines('in_1', ['lines' => [['amount' => 100]]])],
            ['POST', '/v1/invoices/in_1/update_lines', fn ($c) => $c->invoices->updateLines('in_1', ['lines' => [['id' => 'il_1', 'quantity' => 2]]])],
            ['POST', '/v1/invoices/in_1/remove_lines', fn ($c) => $c->invoices->removeLines('in_1', ['lines' => [['id' => 'il_1']]])],
            ['GET', '/v1/invoice_payments', fn ($c) => $c->invoicePayments->all()],
            ['GET', '/v1/invoice_payments/inpay_1', fn ($c) => $c->invoicePayments->retrieve('inpay_1')],
            ['GET', '/v1/invoiceitems', fn ($c) => $c->invoiceItems->all()],
            ['GET', '/v1/invoiceitems/ii_1', fn ($c) => $c->invoiceItems->retrieve('ii_1')],
            ['POST', '/v1/invoiceitems', fn ($c) => $c->invoiceItems->create(['customer' => 'cus_1', 'amount' => 500, 'currency' => 'usd'])],
            ['POST', '/v1/invoiceitems/ii_1', fn ($c) => $c->invoiceItems->update('ii_1', ['description' => 'd'])],
            ['DELETE', '/v1/invoiceitems/ii_1', fn ($c) => $c->invoiceItems->delete('ii_1')],
            ['GET', '/v1/credit_notes', fn ($c) => $c->creditNotes->all()],
            ['GET', '/v1/credit_notes/preview', fn ($c) => $c->creditNotes->preview(['invoice' => 'in_1', 'amount' => 100])],
            ['GET', '/v1/credit_notes/preview/lines', fn ($c) => $c->creditNotes->previewLines(['invoice' => 'in_1', 'amount' => 100])],
            ['GET', '/v1/credit_notes/cn_1', fn ($c) => $c->creditNotes->retrieve('cn_1')],
            ['GET', '/v1/credit_notes/cn_1/lines', fn ($c) => $c->creditNotes->allLines('cn_1')],
            ['POST', '/v1/credit_notes', fn ($c) => $c->creditNotes->create(['invoice' => 'in_1', 'amount' => 100])],
            ['POST', '/v1/credit_notes/cn_1', fn ($c) => $c->creditNotes->update('cn_1', ['memo' => 'm'])],
            ['POST', '/v1/credit_notes/cn_1/void', fn ($c) => $c->creditNotes->void('cn_1')],

            // payments
            ['GET', '/v1/payments', fn ($c) => $c->payments->all()],
            ['GET', '/v1/payments/pay_1', fn ($c) => $c->payments->retrieve('pay_1')],
            ['POST', '/v1/payments', fn ($c) => $c->payments->create(['invoice' => 'in_1'])],
            ['GET', '/v1/payments/pay_1/refunds', fn ($c) => $c->refunds->all('pay_1')],
            ['GET', '/v1/payments/pay_1/refunds/re_1', fn ($c) => $c->refunds->retrieve('pay_1', 're_1')],
            ['POST', '/v1/payments/pay_1/refunds', fn ($c) => $c->refunds->create('pay_1', ['reference' => 'rf_1'])],
            ['POST', '/v1/payments/pay_1/refunds/re_1', fn ($c) => $c->refunds->update('pay_1', 're_1', ['status' => 'succeeded'])],

            // events, webhooks, settings
            ['GET', '/v1/events', fn ($c) => $c->events->all(['type' => 'invoice.*'])],
            ['GET', '/v1/events/evt_1', fn ($c) => $c->events->retrieve('evt_1')],
            ['POST', '/v1/events/evt_1/resend', fn ($c) => $c->events->resend('evt_1', ['webhook_endpoint' => 'we_1'])],
            ['GET', '/v1/webhook_endpoints', fn ($c) => $c->webhookEndpoints->all()],
            ['GET', '/v1/webhook_endpoints/we_1', fn ($c) => $c->webhookEndpoints->retrieve('we_1')],
            ['POST', '/v1/webhook_endpoints', fn ($c) => $c->webhookEndpoints->create(['url' => 'https://x.test/h', 'enabled_events' => ['*']])],
            ['POST', '/v1/webhook_endpoints/we_1', fn ($c) => $c->webhookEndpoints->update('we_1', ['disabled' => true])],
            ['DELETE', '/v1/webhook_endpoints/we_1', fn ($c) => $c->webhookEndpoints->delete('we_1')],
            ['POST', '/v1/webhook_endpoints/we_1/rotate_secret', fn ($c) => $c->webhookEndpoints->rotateSecret('we_1')],
            ['POST', '/v1/webhook_endpoints/we_1/test', fn ($c) => $c->webhookEndpoints->test('we_1')],
            ['GET', '/v1/webhook_endpoints/we_1/deliveries', fn ($c) => $c->webhookEndpoints->allDeliveries('we_1')],
            ['GET', '/v1/webhook_deliveries/whd_1', fn ($c) => $c->webhookEndpoints->retrieveDelivery('whd_1')],
            ['POST', '/v1/webhook_deliveries/whd_1/resend', fn ($c) => $c->webhookEndpoints->resendDelivery('whd_1')],
            ['GET', '/v1/account', fn ($c) => $c->account->retrieve()],
            ['GET', '/v1/billing_settings', fn ($c) => $c->billingSettings->retrieve()],
            ['POST', '/v1/billing_settings', fn ($c) => $c->billingSettings->update(['renewal_grace_hours' => 12])],

            // checkout and portal
            ['GET', '/v1/checkout/sessions', fn ($c) => $c->checkout->sessions->all()],
            ['GET', '/v1/checkout/sessions/cs_1', fn ($c) => $c->checkout->sessions->retrieve('cs_1')],
            ['GET', '/v1/checkout/sessions/cs_1/line_items', fn ($c) => $c->checkout->sessions->allLineItems('cs_1')],
            ['POST', '/v1/checkout/sessions', fn ($c) => $c->checkout->sessions->create(['mode' => 'subscription'])],
            ['POST', '/v1/checkout/sessions/cs_1/expire', fn ($c) => $c->checkout->sessions->expire('cs_1')],
            ['GET', '/v1/billing_portal/configurations', fn ($c) => $c->billingPortal->configurations->all()],
            ['GET', '/v1/billing_portal/configurations/bpc_1', fn ($c) => $c->billingPortal->configurations->retrieve('bpc_1')],
            ['POST', '/v1/billing_portal/configurations', fn ($c) => $c->billingPortal->configurations->create(['name' => 'n'])],
            ['POST', '/v1/billing_portal/configurations/bpc_1', fn ($c) => $c->billingPortal->configurations->update('bpc_1', ['name' => 'n'])],
            ['POST', '/v1/billing_portal/sessions', fn ($c) => $c->billingPortal->sessions->create(['customer' => 'cus_1'])],

            // usage-based billing
            ['GET', '/v1/billing/meters', fn ($c) => $c->billing->meters->all()],
            ['GET', '/v1/billing/meters/mtr_1', fn ($c) => $c->billing->meters->retrieve('mtr_1')],
            ['POST', '/v1/billing/meters', fn ($c) => $c->billing->meters->create(['display_name' => 'API calls'])],
            ['POST', '/v1/billing/meters/mtr_1', fn ($c) => $c->billing->meters->update('mtr_1', ['display_name' => 'n'])],
            ['POST', '/v1/billing/meters/mtr_1/deactivate', fn ($c) => $c->billing->meters->deactivate('mtr_1')],
            ['POST', '/v1/billing/meters/mtr_1/reactivate', fn ($c) => $c->billing->meters->reactivate('mtr_1')],
            ['GET', '/v1/billing/meters/mtr_1/event_summaries', fn ($c) => $c->billing->meters->allEventSummaries('mtr_1', ['customer' => 'cus_1'])],
            ['POST', '/v1/billing/meter_events', fn ($c) => $c->billing->meterEvents->create(['event_name' => 'api_call', 'payload' => ['value' => '1']])],
            ['POST', '/v1/billing/meter_event_adjustments', fn ($c) => $c->billing->meterEventAdjustments->create(['event_name' => 'api_call', 'type' => 'cancel'])],

            // payment methods
            ['GET', '/v1/payment_gateways/drivers', fn ($c) => $c->paymentGateways->drivers()],
            ['GET', '/v1/payment_gateways', fn ($c) => $c->paymentGateways->all()],
            ['GET', '/v1/payment_gateways/pgw_1', fn ($c) => $c->paymentGateways->retrieve('pgw_1')],
            ['POST', '/v1/payment_gateways', fn ($c) => $c->paymentGateways->create(['driver' => 'zarinpal'])],
            ['POST', '/v1/payment_gateways/pgw_1', fn ($c) => $c->paymentGateways->update('pgw_1', ['active' => false])],
            ['POST', '/v1/payment_gateways/pgw_1/register_webhook', fn ($c) => $c->paymentGateways->registerWebhook('pgw_1')],
            ['DELETE', '/v1/payment_gateways/pgw_1', fn ($c) => $c->paymentGateways->delete('pgw_1')],
            ['GET', '/v1/payment_methods', fn ($c) => $c->paymentMethods->all(['customer' => 'cus_1'])],
            ['GET', '/v1/payment_methods/pm_1', fn ($c) => $c->paymentMethods->retrieve('pm_1')],
            ['POST', '/v1/payment_methods', fn ($c) => $c->paymentMethods->create(['type' => 'card'])],
            ['POST', '/v1/payment_methods/pm_1', fn ($c) => $c->paymentMethods->update('pm_1', ['metadata' => ['a' => 'b']])],
            ['POST', '/v1/payment_methods/pm_1/attach', fn ($c) => $c->paymentMethods->attach('pm_1', ['customer' => 'cus_1'])],
            ['POST', '/v1/payment_methods/pm_1/detach', fn ($c) => $c->paymentMethods->detach('pm_1')],
            ['GET', '/v1/customers/cus_1/payment_methods', fn ($c) => $c->customers->allPaymentMethods('cus_1')],
            ['GET', '/v1/customers/cus_1/payment_methods/pm_1', fn ($c) => $c->customers->retrievePaymentMethod('cus_1', 'pm_1')],

            // entitlements
            ['GET', '/v1/entitlements/features', fn ($c) => $c->entitlements->features->all()],
            ['GET', '/v1/entitlements/features/feat_1', fn ($c) => $c->entitlements->features->retrieve('feat_1')],
            ['POST', '/v1/entitlements/features', fn ($c) => $c->entitlements->features->create(['name' => 'SSO', 'lookup_key' => 'sso'])],
            ['POST', '/v1/entitlements/features/feat_1', fn ($c) => $c->entitlements->features->update('feat_1', ['name' => 'n'])],
            ['GET', '/v1/entitlements/active_entitlements', fn ($c) => $c->entitlements->activeEntitlements->all(['customer' => 'cus_1'])],
            ['GET', '/v1/entitlements/active_entitlements/ent_1', fn ($c) => $c->entitlements->activeEntitlements->retrieve('ent_1')],
            ['GET', '/v1/products/prod_1/features', fn ($c) => $c->products->allFeatures('prod_1')],
            ['GET', '/v1/products/prod_1/features/prodft_1', fn ($c) => $c->products->retrieveFeature('prod_1', 'prodft_1')],
            ['POST', '/v1/products/prod_1/features', fn ($c) => $c->products->createFeature('prod_1', ['entitlement_feature' => 'feat_1'])],
            ['DELETE', '/v1/products/prod_1/features/prodft_1', fn ($c) => $c->products->deleteFeature('prod_1', 'prodft_1')],

            // payment links and pricing tables
            ['GET', '/v1/payment_links', fn ($c) => $c->paymentLinks->all()],
            ['GET', '/v1/payment_links/plink_1', fn ($c) => $c->paymentLinks->retrieve('plink_1')],
            ['POST', '/v1/payment_links', fn ($c) => $c->paymentLinks->create(['line_items' => [['price' => 'price_1', 'quantity' => 1]]])],
            ['POST', '/v1/payment_links/plink_1', fn ($c) => $c->paymentLinks->update('plink_1', ['active' => false])],
            ['GET', '/v1/payment_links/plink_1/line_items', fn ($c) => $c->paymentLinks->allLineItems('plink_1')],
            ['GET', '/v1/pricing_tables/prctbl_1', fn ($c) => $c->pricingTables->retrieve('prctbl_1')],

            // quotes
            ['GET', '/v1/quotes', fn ($c) => $c->quotes->all()],
            ['GET', '/v1/quotes/qt_1', fn ($c) => $c->quotes->retrieve('qt_1')],
            ['POST', '/v1/quotes', fn ($c) => $c->quotes->create(['customer' => 'cus_1', 'line_items' => [['price' => 'price_1']]])],
            ['POST', '/v1/quotes/qt_1', fn ($c) => $c->quotes->update('qt_1', ['description' => 'd'])],
            ['POST', '/v1/quotes/qt_1/finalize', fn ($c) => $c->quotes->finalizeQuote('qt_1')],
            ['POST', '/v1/quotes/qt_1/accept', fn ($c) => $c->quotes->accept('qt_1')],
            ['POST', '/v1/quotes/qt_1/cancel', fn ($c) => $c->quotes->cancel('qt_1')],
            ['GET', '/v1/quotes/qt_1/line_items', fn ($c) => $c->quotes->allLineItems('qt_1')],
            ['GET', '/v1/quotes/qt_1/computed_upfront_line_items', fn ($c) => $c->quotes->allComputedUpfrontLineItems('qt_1')],
            ['GET', '/v1/quotes/qt_1/pdf', fn ($c) => $c->quotes->pdf('qt_1')],

            // reporting
            ['GET', '/v1/reporting/report_runs', fn ($c) => $c->reporting->reportRuns->all()],
            ['GET', '/v1/reporting/report_runs/frr_1', fn ($c) => $c->reporting->reportRuns->retrieve('frr_1')],
            ['POST', '/v1/reporting/report_runs', fn ($c) => $c->reporting->reportRuns->create(['report_type' => 'mrr.monthly.1'])],

            // credit grants
            ['GET', '/v1/billing/credit_grants', fn ($c) => $c->billing->creditGrants->all(['customer' => 'cus_1'])],
            ['GET', '/v1/billing/credit_grants/credgr_1', fn ($c) => $c->billing->creditGrants->retrieve('credgr_1')],
            ['POST', '/v1/billing/credit_grants', fn ($c) => $c->billing->creditGrants->create(['customer' => 'cus_1', 'category' => 'promotional', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'usd', 'value' => 1000]]])],
            ['POST', '/v1/billing/credit_grants/credgr_1', fn ($c) => $c->billing->creditGrants->update('credgr_1', ['metadata' => ['a' => 'b']])],
            ['POST', '/v1/billing/credit_grants/credgr_1/expire', fn ($c) => $c->billing->creditGrants->expire('credgr_1')],
            ['POST', '/v1/billing/credit_grants/credgr_1/void', fn ($c) => $c->billing->creditGrants->voidGrant('credgr_1')],
            ['GET', '/v1/billing/credit_balance_summary', fn ($c) => $c->billing->creditBalanceSummary->retrieve(['customer' => 'cus_1'])],
            ['GET', '/v1/billing/credit_balance_transactions', fn ($c) => $c->billing->creditBalanceTransactions->all(['customer' => 'cus_1'])],
            ['GET', '/v1/billing/credit_balance_transactions/cbtxn_1', fn ($c) => $c->billing->creditBalanceTransactions->retrieve('cbtxn_1')],
            ['GET', '/v1/billing/usage_corrections', fn ($c) => $c->billing->usageCorrections->all(['customer' => 'cus_1'])],
            ['GET', '/v1/billing/usage_corrections/uscor_1', fn ($c) => $c->billing->usageCorrections->retrieve('uscor_1')],
            ['GET', '/v1/billing/dunning_policies', fn ($c) => $c->billing->dunningPolicies->all()],
            ['GET', '/v1/billing/dunning_policies/dunp_1', fn ($c) => $c->billing->dunningPolicies->retrieve('dunp_1')],
            ['POST', '/v1/billing/dunning_policies', fn ($c) => $c->billing->dunningPolicies->create(['name' => 'Enterprise'])],
            ['POST', '/v1/billing/dunning_policies/dunp_1', fn ($c) => $c->billing->dunningPolicies->update('dunp_1', ['access_cutoff_days' => 3])],
            ['DELETE', '/v1/billing/dunning_policies/dunp_1', fn ($c) => $c->billing->dunningPolicies->delete('dunp_1')],

            // tax
            ['GET', '/v1/tax/settings', fn ($c) => $c->tax->settings->retrieve()],
            ['POST', '/v1/tax/settings', fn ($c) => $c->tax->settings->update(['defaults' => ['tax_behavior' => 'exclusive']])],
            ['GET', '/v1/tax/registrations', fn ($c) => $c->tax->registrations->all()],
            ['GET', '/v1/tax/registrations/taxreg_1', fn ($c) => $c->tax->registrations->retrieve('taxreg_1')],
            ['POST', '/v1/tax/registrations', fn ($c) => $c->tax->registrations->create(['country' => 'DE', 'active_from' => 'now'])],
            ['POST', '/v1/tax/registrations/taxreg_1', fn ($c) => $c->tax->registrations->update('taxreg_1', ['expires_at' => 'now'])],

            // test clocks
            ['GET', '/v1/test_helpers/test_clocks', fn ($c) => $c->testHelpers->testClocks->all()],
            ['GET', '/v1/test_helpers/test_clocks/clock_1', fn ($c) => $c->testHelpers->testClocks->retrieve('clock_1')],
            ['POST', '/v1/test_helpers/test_clocks', fn ($c) => $c->testHelpers->testClocks->create(['frozen_time' => 1767225600])],
            ['POST', '/v1/test_helpers/test_clocks/clock_1/advance', fn ($c) => $c->testHelpers->testClocks->advance('clock_1', ['frozen_time' => 1767312000])],
            ['DELETE', '/v1/test_helpers/test_clocks/clock_1', fn ($c) => $c->testHelpers->testClocks->delete('clock_1')],
        ];
    }
}
