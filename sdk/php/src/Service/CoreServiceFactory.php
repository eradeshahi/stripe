<?php

namespace BillingPlatform\Sdk\Service;

class CoreServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'account' => AccountService::class,
        'customers' => CustomerService::class,
        'products' => ProductService::class,
        'prices' => PriceService::class,
        'coupons' => CouponService::class,
        'promotionCodes' => PromotionCodeService::class,
        'taxRates' => TaxRateService::class,
        'subscriptions' => SubscriptionService::class,
        'subscriptionItems' => SubscriptionItemService::class,
        'subscriptionSchedules' => SubscriptionScheduleService::class,
        'quotes' => QuoteService::class,
        'invoices' => InvoiceService::class,
        'invoicePayments' => InvoicePaymentService::class,
        'invoiceItems' => InvoiceItemService::class,
        'creditNotes' => CreditNoteService::class,
        'paymentGateways' => PaymentGatewayService::class,
        'paymentMethods' => PaymentMethodService::class,
        'payments' => PaymentService::class,
        'refunds' => RefundService::class,
        'events' => EventService::class,
        'webhookEndpoints' => WebhookEndpointService::class,
        'billingSettings' => BillingSettingsService::class,
        'paymentLinks' => PaymentLinkService::class,
        'pricingTables' => PricingTableService::class,
        'checkout' => Checkout\CheckoutServiceFactory::class,
        'billingPortal' => BillingPortal\BillingPortalServiceFactory::class,
        'billing' => Billing\BillingServiceFactory::class,
        'entitlements' => Entitlements\EntitlementsServiceFactory::class,
        'reporting' => Reporting\ReportingServiceFactory::class,
        'tax' => Tax\TaxServiceFactory::class,
        'testHelpers' => TestHelpers\TestHelpersServiceFactory::class,
    ];
}
