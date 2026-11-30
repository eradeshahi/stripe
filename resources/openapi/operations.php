<?php

// Per-route curation merged by `php artisan docs:openapi` over what it derives from routes and controllers.
// Operation keys: summary, description (the scope sentence is appended), tag, operationId, path (path parameter
// overrides), list (pagination parameters), query (ordered: a name keeps the derived parameter), expand (enum or
// false), body (schema name, inline schema or false), body_required, response (200 schema), responses (by code,
// null removes), extra (copied verbatim). undocumented_parameters: body fields never added to schemas automatically.

return [
    'controller_tags' => [
        'AccountController' => 'Account',
        'BillingMetersController' => 'Billing meters',
        'BillingPortalConfigurationsController' => 'Customer portal',
        'BillingPortalSessionsController' => 'Customer portal',
        'BillingSettingsController' => 'Billing settings',
        'DunningPoliciesController' => 'Billing settings',
        'ActiveEntitlementsController' => 'Entitlements',
        'CheckoutSessionsController' => 'Checkout sessions',
        'CouponsController' => 'Coupons',
        'CreditBalanceController' => 'Credit balance',
        'CreditGrantsController' => 'Credit grants',
        'CreditNotesController' => 'Credit notes',
        'CustomerBalanceTransactionsController' => 'Customers',
        'CustomerTaxIdsController' => 'Customers',
        'CustomersController' => 'Customers',
        'DiscountsController' => 'Discounts',
        'EntitlementFeaturesController' => 'Entitlements',
        'EventsController' => 'Events',
        'InvoiceItemsController' => 'Invoice items',
        'InvoiceLinesController' => 'Invoices',
        'InvoicePaymentsController' => 'Invoice payments',
        'InvoicesController' => 'Invoices',
        'MeterEventSummariesController' => 'Billing meters',
        'MeterEventsController' => 'Meter events',
        'PaymentLinksController' => 'Payment links',
        'PaymentGatewaysController' => 'Payment gateways',
        'PaymentMethodsController' => 'Payment methods',
        'PaymentsController' => 'Payments',
        'PricingTablesController' => 'Pricing tables',
        'PricesController' => 'Prices',
        'QuotesController' => 'Quotes',
        'ProductsController' => 'Products',
        'PromotionCodesController' => 'Promotion codes',
        'ProductFeaturesController' => 'Entitlements',
        'RefundsController' => 'Refunds',
        'ReportRunsController' => 'Reporting',
        'SubscriptionItemsController' => 'Subscription items',
        'SubscriptionSchedulesController' => 'Subscription schedules',
        'SubscriptionsController' => 'Subscriptions',
        'TaxRatesController' => 'Tax rates',
        'TaxRegistrationsController' => 'Tax',
        'TaxSettingsController' => 'Tax',
        'TestClocksController' => 'Test clocks',
        'UsageRecordsController' => 'Subscription items',
        'WebhookDeliveriesController' => 'Webhook endpoints',
        'WebhookEndpointsController' => 'Webhook endpoints',
    ],
    'path_parameters' => [
        'clock' => 'Test clock id (clock_...).',
        'configuration' => 'Portal configuration id (bpc_...).',
        'coupon' => 'Coupon id.',
        'creditBalanceTransaction' => 'Credit balance transaction id (credtxn_...).',
        'creditGrant' => 'Credit grant id (credgr_...).',
        'customer' => 'Customer id (cus_...).',
        'activeEntitlement' => 'Active entitlement id (ent_...).',
        'event' => 'Event id (evt_...).',
        'feature' => 'Feature id (feat_...).',
        'invoice' => 'Invoice id (in_...).',
        'item' => 'Invoice item id (ii_...).',
        'line' => 'Invoice line item id (il_...).',
        'meter' => 'Billing meter id (mtr_...).',
        'note' => 'Credit note id (cn_...).',
        'payment' => 'Payment id (pay_...).',
        'paymentGateway' => 'Payment gateway id (pgw_...).',
        'paymentLink' => 'Payment link id (plink_...).',
        'payment_method' => 'Payment method id (pm_...).',
        'price' => 'Price id (price_...).',
        'pricingTable' => 'Pricing table id (prctbl_...).',
        'product' => 'Product id (prod_... or a custom id).',
        'productFeature' => 'Product feature id (prodft_...).',
        'promotionCode' => 'Promotion code id (promo_...).',
        'quote' => 'Quote id (qt_...).',
        'refund' => 'Refund id (re_...).',
        'registration' => 'Tax registration id (taxreg_...).',
        'reportRun' => 'Report run id (frr_...).',
        'session' => 'Checkout session id (cs_...).',
        'subscription' => 'Subscription id (sub_...).',
        'subscriptionItem' => 'Subscription item id (si_...).',
        'subscriptionSchedule' => 'Subscription schedule id (sub_sched_...).',
        'taxRate' => 'Tax rate id (txr_...).',
        'taxid' => 'Tax ID id (txi_...).',
        'transaction' => 'Balance transaction id (cbtxn_...).',
        'webhookDelivery' => 'Webhook delivery id (whd_...).',
        'webhookEndpoint' => 'Webhook endpoint id (we_...).',
    ],
    'resource_schemas' => [
        'CheckoutSessionItemResource' => 'CheckoutSessionLineItem',
        'CreditNoteLineResource' => 'CreditNoteLineItem',
        'CustomerBalanceTransactionResource' => 'CustomerBalanceTransaction',
        'QuoteLineItemResource' => 'QuoteLineItem',
    ],
    'undocumented_parameters' => [],
    'operations' => [
        'DELETE /v1/coupons/{coupon}' => [
            'summary' => 'Delete a coupon',
            'description' => 'Existing discounts keep working.',
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/DeletedObject'],
                    [
                        'type' => 'object',
                        'properties' => [
                            'object' => [
                                'type' => 'string',
                                'enum' => ['coupon'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'DELETE /v1/customers/{customer}' => ['summary' => 'Delete a customer'],
        'DELETE /v1/customers/{customer}/discount' => [
            'summary' => 'Remove the customer discount',
            'description' => 'Emits `customer.discount.deleted`.',
        ],
        'DELETE /v1/customers/{customer}/tax_ids/{taxid}' => ['summary' => 'Delete a tax ID'],
        'DELETE /v1/invoiceitems/{item}' => ['summary' => 'Delete an invoice item'],
        'DELETE /v1/invoices/{invoice}' => ['summary' => 'Delete a draft invoice'],
        'DELETE /v1/products/{product}' => [
            'summary' => 'Delete a product',
            'description' => 'Rejected while the product has prices; archive with `active=false` instead.',
        ],
        'DELETE /v1/products/{product}/features/{productFeature}' => [
            'summary' => 'Detach a feature from a product',
            'description' => 'Customers lose the feature unless another subscription still grants it (`entitlements.active_entitlement_summary.updated`).',
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/DeletedObject'],
                    [
                        'type' => 'object',
                        'properties' => [
                            'object' => [
                                'type' => 'string',
                                'enum' => ['product_feature'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'DELETE /v1/subscription_items/{subscriptionItem}' => [
            'summary' => 'Delete a subscription item',
            'body' => 'SubscriptionItemDeleteParams',
            'body_required' => false,
        ],
        'DELETE /v1/subscriptions/{subscription}' => [
            'summary' => 'Cancel a subscription now',
            'body' => 'SubscriptionCancelParams',
            'body_required' => false,
        ],
        'DELETE /v1/subscriptions/{subscription}/discount' => ['summary' => 'Remove the subscription discount'],
        'DELETE /v1/test_helpers/test_clocks/{clock}' => [
            'summary' => 'Delete a test clock',
            'description' => 'Also deletes the customers attached to it.

Test mode only (live keys get `400`).',
        ],
        'DELETE /v1/payment_gateways/{paymentGateway}' => [
            'summary' => 'Delete a payment gateway',
            'description' => '409 while a payment of this gateway is pending or a redirect is younger than 24 hours; deactivate it instead.',
        ],
        'DELETE /v1/webhook_endpoints/{webhookEndpoint}' => ['summary' => 'Delete a webhook endpoint'],
        'GET /v1/billing/credit_balance_summary' => ['summary' => 'Retrieve a credit balance summary', 'description' => 'Per currency: `available_balance` (usable on invoices now) and `ledger_balance` (also counts grants that start later). `currency` and `filter[applicability_scope][price_type]` narrow it.', 'response' => ['$ref' => '#/components/schemas/CreditBalanceSummary']],
        'GET /v1/billing/meters' => [
            'summary' => 'List meters',
            'query' => [
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['active', 'inactive'],
                    ],
                ],
            ],
        ],
        'GET /v1/billing/meters/{meter}' => ['summary' => 'Retrieve a meter'],
        'GET /v1/billing/meters/{meter}/event_summaries' => [
            'summary' => 'List meter event summaries',
            'query' => [
                ['$ref' => '#/components/parameters/Limit'],
                ['$ref' => '#/components/parameters/StartingAfter'],
                ['$ref' => '#/components/parameters/EndingBefore'],
                [
                    'name' => 'customer',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
                [
                    'name' => 'start_time',
                    'in' => 'query',
                    'required' => true,
                    'schema' => [
                        'type' => 'integer',
                        'format' => 'unix-time',
                        'description' => 'Aligned to the minute.',
                    ],
                ],
                [
                    'name' => 'end_time',
                    'in' => 'query',
                    'required' => true,
                    'schema' => [
                        'type' => 'integer',
                        'format' => 'unix-time',
                        'description' => 'Aligned to the minute.',
                    ],
                ],
                [
                    'name' => 'value_grouping_window',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['hour', 'day'],
                    ],
                ],
            ],
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/ListObject'],
                    [
                        'type' => 'object',
                        'properties' => [
                            'data' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/MeterEventSummary'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/billing_portal/configurations' => [
            'summary' => 'List portal configurations',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                [
                    'name' => 'is_default',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/billing_portal/configurations/{configuration}' => ['summary' => 'Retrieve a portal configuration'],
        'GET /v1/account' => ['summary' => 'Retrieve the account', 'description' => 'The authenticated merchant account. Account data is the same in test and live mode. Fails with 403 account_suspended while the account is suspended, like every other call.'],
        'GET /v1/billing_settings' => ['summary' => 'Retrieve billing settings'],
        'GET /v1/billing/dunning_policies' => ['summary' => 'List dunning policies', 'description' => 'Not in Stripe. Newest first.'],
        'GET /v1/billing/dunning_policies/{dunningPolicy}' => ['summary' => 'Retrieve a dunning policy'],
        'DELETE /v1/billing/dunning_policies/{dunningPolicy}' => ['summary' => 'Delete a dunning policy', 'description' => 'Fails with 409 while a customer or subscription still uses it.'],
        'GET /v1/tax/registrations' => ['summary' => 'List tax registrations', 'description' => 'Filter with status=all|active|scheduled|expired.'],
        'POST /v1/tax/registrations' => ['summary' => 'Create a tax registration', 'description' => 'Automatic tax only charges where the account has an active registration.'],
        'GET /v1/tax/registrations/{registration}' => ['summary' => 'Retrieve a tax registration'],
        'POST /v1/tax/registrations/{registration}' => ['summary' => 'Update a tax registration', 'description' => 'Sets expires_at, and active_from while the registration is still scheduled.'],
        'GET /v1/tax/settings' => ['summary' => 'Retrieve tax settings'],
        'POST /v1/tax/settings' => ['summary' => 'Update tax settings', 'description' => 'Default tax behavior and head office, used by automatic tax.'],
        'GET /v1/checkout/sessions' => [
            'summary' => 'List checkout sessions',
            'query' => [
                'customer',
                'subscription',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['open', 'complete', 'expired'],
                    ],
                ],
                [
                    'name' => 'payment_status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['paid', 'unpaid', 'no_payment_required'],
                    ],
                ],
                'client_reference_id',
                'payment_link',
            ],
        ],
        'GET /v1/checkout/sessions/{session}' => ['summary' => 'Retrieve a checkout session'],
        'GET /v1/checkout/sessions/{session}/line_items' => ['summary' => 'List checkout session line items', 'list' => true],
        'GET /v1/coupons' => ['summary' => 'List coupons'],
        'GET /v1/coupons/{coupon}' => ['summary' => 'Retrieve a coupon'],
        'GET /v1/credit_notes' => [
            'summary' => 'List credit notes',
            'query' => ['invoice', 'customer'],
        ],
        'GET /v1/credit_notes/preview' => [
            'summary' => 'Preview a credit note',
            'description' => 'Takes every CreditNoteCreateParams field as a query string. Nothing is stored.',
            'query' => [
                [
                    'name' => 'invoice',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
                [
                    'name' => 'amount',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'integer'],
                ],
            ],
        ],
        'GET /v1/credit_notes/preview/lines' => [
            'summary' => 'Preview credit note lines',
            'description' => 'Takes every CreditNoteCreateParams field as a query string.',
            'list' => true,
            'query' => [
                [
                    'name' => 'invoice',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
            ],
        ],
        'GET /v1/credit_notes/{note}' => ['summary' => 'Retrieve a credit note'],
        'GET /v1/credit_notes/{note}/lines' => ['summary' => 'List credit note lines'],
        'GET /v1/customers' => [
            'summary' => 'List customers',
            'query' => [
                [
                    'name' => 'email',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'string'],
                    'description' => 'Case-insensitive exact match.',
                ],
                'external_id',
                [
                    'name' => 'test_clock',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'string'],
                    'description' => 'Defaults to customers without a test clock.',
                ],
            ],
        ],
        'GET /v1/customers/search' => [
            'summary' => 'Search customers',
            'query' => [
                [
                    'name' => 'query',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string', 'maxLength' => 1000],
                    'description' => 'Search query: field:\'value\', ~ for substring, - negates, clauses joined by AND or OR (not both).',
                ],
                ['$ref' => '#/components/parameters/Limit'],
                [
                    'name' => 'page',
                    'in' => 'query',
                    'schema' => ['type' => 'string'],
                    'description' => 'The next_page cursor of the previous result.',
                ],
            ],
        ],
        'GET /v1/customers/{customer}' => [
            'summary' => 'Retrieve a customer',
            'description' => 'A deleted customer returns `{id, object, deleted: true}`.',
        ],
        'GET /v1/customers/{customer}/balance_transactions' => ['summary' => 'List balance transactions'],
        'GET /v1/customers/{customer}/balance_transactions/{transaction}' => ['summary' => 'Retrieve a balance transaction'],
        'GET /v1/customers/{customer}/tax_ids' => ['summary' => 'List tax IDs'],
        'GET /v1/customers/{customer}/tax_ids/{taxid}' => ['summary' => 'Retrieve a tax ID'],
        'GET /v1/entitlements/active_entitlements' => [
            'summary' => 'List a customer\'s active entitlements',
            'description' => 'The features the customer has through subscriptions that are `active`, `trialing` or `past_due`.',
            'query' => [
                [
                    'name' => 'customer',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
            ],
        ],
        'GET /v1/entitlements/active_entitlements/{activeEntitlement}' => ['summary' => 'Retrieve an active entitlement'],
        'GET /v1/entitlements/features' => [
            'summary' => 'List features',
            'description' => 'Archived features are included unless `archived` is set.',
            'query' => [
                'lookup_key',
                [
                    'name' => 'archived',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/entitlements/features/{feature}' => ['summary' => 'Retrieve a feature'],
        'GET /v1/events' => [
            'summary' => 'List events',
            'description' => 'Events are kept for 30 days.',
            'query' => [
                [
                    'name' => 'type',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'string'],
                    'description' => 'Exact type or family.* wildcard.',
                ],
                [
                    'name' => 'types[]',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'maxItems' => 20,
                    ],
                    'description' => 'Exclusive with type.',
                ],
                [
                    'name' => 'delivery_success',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/events/{event}' => ['summary' => 'Retrieve an event'],
        'GET /v1/invoice_payments' => [
            'summary' => 'List invoice payments',
            'query' => [
                'invoice',
                'payment',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['paid'],
                    ],
                ],
            ],
        ],
        'GET /v1/invoice_payments/{payment}' => [
            'summary' => 'Retrieve an invoice payment',
            'path' => [
                'payment' => [
                    'name' => 'payment',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                    'description' => 'Invoice payment id (inpay_...).',
                ],
            ],
        ],
        'GET /v1/invoiceitems' => [
            'summary' => 'List invoice items',
            'query' => [
                'customer',
                'invoice',
                [
                    'name' => 'pending',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                    'description' => 'Only items not yet on an invoice.',
                ],
            ],
        ],
        'GET /v1/invoiceitems/{item}' => ['summary' => 'Retrieve an invoice item'],
        'GET /v1/invoices' => [
            'summary' => 'List invoices',
            'query' => [
                'customer',
                'subscription',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['draft', 'open', 'paid', 'void', 'uncollectible'],
                    ],
                ],
                [
                    'name' => 'collection_method',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['charge_automatically', 'send_invoice'],
                    ],
                ],
                [
                    'name' => 'due_date',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp (gte) or due_date[gt|gte|lt|lte].',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/invoices/upcoming' => [
            'summary' => 'Preview the upcoming invoice',
            'description' => 'Accepts every InvoicePreviewParams field in bracket query form (`invoice_items[0][amount]=500`, `subscription_details[items][0][price]=price_...`). Nothing is stored.',
            'query' => ['customer', 'subscription', 'currency'],
        ],
        'GET /v1/invoices/{invoice}' => ['summary' => 'Retrieve an invoice'],
        'GET /v1/invoices/{invoice}/lines' => ['summary' => 'List invoice line items'],
        'GET /v1/payment_links' => [
            'summary' => 'List payment links',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/payment_links/{paymentLink}' => ['summary' => 'Retrieve a payment link'],
        'GET /v1/payment_links/{paymentLink}/line_items' => ['summary' => 'List payment link line items', 'list' => true],
        'GET /v1/customers/{customer}/payment_methods' => ['summary' => 'List a customer\'s payment methods', 'description' => 'Same as GET /v1/payment_methods?customer=.'],
        'GET /v1/payment_gateways' => ['summary' => 'List payment gateways'],
        'GET /v1/payment_gateways/drivers' => [
            'summary' => 'List the installed gateway drivers',
            'description' => 'What each driver needs (credential fields), collects (currencies, minimum amounts) and can do (capabilities).',
            'list' => false,
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/ListObject'],
                    ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PaymentGatewayDriver']]]],
                ],
            ],
        ],
        'GET /v1/payment_gateways/{paymentGateway}' => ['summary' => 'Retrieve a payment gateway'],
        'GET /v1/payment_methods' => [
            'summary' => 'List payment methods',
            'query' => [
                'customer',
                [
                    'name' => 'type',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'string', 'enum' => ['card', 'external']],
                ],
            ],
        ],
        'GET /v1/payment_methods/{payment_method}' => ['summary' => 'Retrieve a payment method'],
        'GET /v1/customers/{customer}/payment_methods/{payment_method}' => ['summary' => 'Retrieve a customer\'s payment method', 'description' => '404 unless the payment method is attached to that customer.'],
        'GET /v1/payments' => [
            'summary' => 'List payments',
            'query' => [
                'invoice',
                'customer',
                'provider',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'],
                    ],
                ],
                [
                    'name' => 'requires_refund',
                    'in' => 'query',
                    'required' => false,
                    'description' => 'true: only payments whose collected money still needs a refund (requires_refund_at set); false: the others.',
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/payments/{payment}' => ['summary' => 'Retrieve a payment'],
        'GET /v1/payments/{payment}/refunds' => ['summary' => 'List refunds of a payment'],
        'GET /v1/payments/{payment}/refunds/{refund}' => ['summary' => 'Retrieve a refund'],
        'GET /v1/prices' => [
            'summary' => 'List prices',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                'currency',
                'product',
                [
                    'name' => 'type',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['one_time', 'recurring'],
                    ],
                ],
                [
                    'name' => 'lookup_keys[]',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'maxItems' => 10,
                    ],
                ],
                [
                    'name' => 'recurring',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'interval' => [
                                'type' => 'string',
                                'enum' => ['day', 'week', 'month', 'year'],
                            ],
                            'usage_type' => [
                                'type' => 'string',
                                'enum' => ['licensed', 'metered'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/prices/search' => [
            'summary' => 'Search prices',
            'query' => [
                [
                    'name' => 'query',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string', 'maxLength' => 1000],
                    'description' => 'Search query: field:\'value\', ~ for substring, - negates, clauses joined by AND or OR (not both). Fields: lookup_key, nickname, currency, product, type, active, metadata[\'k\'], created.',
                ],
                ['$ref' => '#/components/parameters/Limit'],
                [
                    'name' => 'page',
                    'in' => 'query',
                    'schema' => ['type' => 'string'],
                    'description' => 'The next_page cursor of the previous result.',
                ],
            ],
        ],
        'GET /v1/prices/{price}' => ['summary' => 'Retrieve a price'],
        'GET /v1/quotes' => [
            'summary' => 'List quotes',
            'query' => [
                'customer',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'string', 'enum' => ['draft', 'open', 'accepted', 'canceled']],
                ],
            ],
        ],
        'GET /v1/quotes/{quote}' => ['summary' => 'Retrieve a quote', 'description' => 'An open quote past `expires_at` is canceled when read.'],
        'GET /v1/quotes/{quote}/computed_upfront_line_items' => [
            'summary' => 'List the line items of the first invoice',
            'description' => 'What the quote bills on acceptance: recurring lines count as zero while a trial or `effective_date` defers them.',
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/ListObject'],
                    ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/QuoteLineItem']]]],
                ],
            ],
        ],
        'GET /v1/quotes/{quote}/line_items' => ['summary' => 'List quote line items', 'list' => true],
        'GET /v1/quotes/{quote}/pdf' => [
            'summary' => 'Download the quote PDF',
            'description' => 'Finalized quotes only.',
            'responses' => [
                '200' => ['description' => 'The quote as a PDF.', 'content' => ['application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']]]],
            ],
        ],
        'POST /v1/quotes' => [
            'summary' => 'Create a quote',
            'description' => 'Creates a draft priced like the first invoice it would turn into. Nothing is billed or redeemed until it is accepted.',
            'body' => 'QuoteCreateParams',
        ],
        'POST /v1/quotes/{quote}' => ['summary' => 'Update a draft quote', 'body' => 'QuoteUpdateParams'],
        'POST /v1/quotes/{quote}/accept' => [
            'summary' => 'Accept a quote',
            'description' => 'Creates the subscription (one-time lines ride on its first invoice) or, without recurring lines, a finalized one-off invoice.',
            'body' => false,
        ],
        'POST /v1/quotes/{quote}/cancel' => ['summary' => 'Cancel a draft or open quote', 'body' => false],
        'POST /v1/quotes/{quote}/finalize' => [
            'summary' => 'Finalize a quote',
            'description' => 'Prices it again, assigns the number and opens it for the customer.',
            'body' => 'QuoteFinalizeParams',
            'body_required' => false,
        ],
        'GET /v1/products' => [
            'summary' => 'List products',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                [
                    'name' => 'ids[]',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'maxItems' => 100,
                    ],
                    'description' => 'Only these product ids.',
                ],
                'url',
            ],
        ],
        'GET /v1/products/search' => [
            'summary' => 'Search products',
            'query' => [
                [
                    'name' => 'query',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string', 'maxLength' => 1000],
                    'description' => 'Search query: field:\'value\', ~ for substring, - negates, clauses joined by AND or OR (not both). Fields: name, description, url, active, metadata[\'k\'], created.',
                ],
                ['$ref' => '#/components/parameters/Limit'],
                [
                    'name' => 'page',
                    'in' => 'query',
                    'schema' => ['type' => 'string'],
                    'description' => 'The next_page cursor of the previous result.',
                ],
            ],
        ],
        'GET /v1/pricing_tables/{pricingTable}' => [
            'summary' => 'Retrieve a pricing table',
            'description' => 'Pricing tables are built in the dashboard; as in Stripe there is no create or update endpoint. The response carries the public `url`, the `embed_code` snippet, the custom colors and the per-price button text and trial days.',
        ],
        'GET /v1/products/{product}' => ['summary' => 'Retrieve a product'],
        'GET /v1/products/{product}/features' => ['summary' => 'List the features of a product'],
        'GET /v1/products/{product}/features/{productFeature}' => ['summary' => 'Retrieve a product feature'],
        'GET /v1/promotion_codes' => [
            'summary' => 'List promotion codes',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                'code',
                'coupon',
                'customer',
            ],
        ],
        'GET /v1/promotion_codes/{promotionCode}' => ['summary' => 'Retrieve a promotion code'],
        'GET /v1/reporting/report_runs' => ['summary' => 'List report runs'],
        'GET /v1/reporting/report_runs/{reportRun}' => [
            'summary' => 'Retrieve a report run',
            'description' => 'Once `status` is `succeeded`, `result.url` is a signed link to the CSV that works for one hour without an API key; every retrieval issues a fresh link. The same file is also served at `/files/report_runs/{id}` to an API key of the same account and mode; that plain url is what event snapshots carry.',
        ],
        'GET /v1/subscription_items' => [
            'summary' => 'List subscription items',
            'query' => [
                [
                    'name' => 'subscription',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
            ],
        ],
        'GET /v1/subscription_items/{subscriptionItem}' => ['summary' => 'Retrieve a subscription item'],
        'GET /v1/subscription_items/{subscriptionItem}/usage_record_summaries' => [
            'summary' => 'List usage record summaries',
            'description' => 'One summary per period, newest first (open period first, `invoice: null`).',
            'list' => true,
            'response' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/ListObject'],
                    [
                        'type' => 'object',
                        'properties' => [
                            'data' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/UsageRecordSummary'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/subscription_schedules' => [
            'summary' => 'List subscription schedules',
            'query' => [
                'customer',
                [
                    'name' => 'scheduled',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                [
                    'name' => 'canceled_at',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp or operators.',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'completed_at',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp or operators.',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'released_at',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp or operators.',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/subscription_schedules/{subscriptionSchedule}' => ['summary' => 'Retrieve a subscription schedule'],
        'GET /v1/subscriptions' => [
            'summary' => 'List subscriptions',
            'query' => [
                'customer',
                'price',
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => [
                            'all',
                            'ended',
                            'incomplete',
                            'incomplete_expired',
                            'trialing',
                            'active',
                            'past_due',
                            'unpaid',
                            'canceled',
                            'paused',
                        ],
                    ],
                    'description' => 'Ended subscriptions are excluded unless asked for.',
                ],
                [
                    'name' => 'collection_method',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['charge_automatically', 'send_invoice'],
                    ],
                ],
                [
                    'name' => 'current_period_start',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp or operators.',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'current_period_end',
                    'in' => 'query',
                    'style' => 'deepObject',
                    'explode' => true,
                    'description' => 'Timestamp or operators.',
                    'schema' => [
                        'oneOf' => [
                            ['type' => 'integer', 'format' => 'unix-time'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'gt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'gte' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lt' => ['type' => 'integer', 'format' => 'unix-time'],
                                    'lte' => ['type' => 'integer', 'format' => 'unix-time'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'GET /v1/invoices/search' => [
            'summary' => 'Search invoices',
            'query' => [
                [
                    'name' => 'query',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string', 'maxLength' => 1000],
                    'description' => 'Search query: field:\'value\', ~ for substring, - negates, clauses joined by AND or OR (not both). Fields: status, customer, subscription, currency, number (~), total and created (>, >=, <, <=), metadata[\'k\']. Example: status:\'open\' AND total>10000.',
                ],
                ['$ref' => '#/components/parameters/Limit'],
                [
                    'name' => 'page',
                    'in' => 'query',
                    'schema' => ['type' => 'string'],
                    'description' => 'The next_page cursor of the previous result.',
                ],
            ],
        ],
        'GET /v1/subscriptions/search' => [
            'summary' => 'Search subscriptions',
            'query' => [
                [
                    'name' => 'query',
                    'in' => 'query',
                    'required' => true,
                    'schema' => ['type' => 'string', 'maxLength' => 1000],
                    'description' => 'Search query: field:\'value\', ~ for substring, - negates, clauses joined by AND or OR (not both). Fields: status, customer, collection_method, currency, price, description (~), metadata[\'k\'], created (>, >=, <, <=). Example: status:\'past_due\' AND metadata[\'plan\']:\'gold\'.',
                ],
                ['$ref' => '#/components/parameters/Limit'],
                [
                    'name' => 'page',
                    'in' => 'query',
                    'schema' => ['type' => 'string'],
                    'description' => 'The next_page cursor of the previous result.',
                ],
            ],
        ],
        'GET /v1/subscriptions/{subscription}' => ['summary' => 'Retrieve a subscription'],
        'GET /v1/tax_rates' => [
            'summary' => 'List tax rates',
            'query' => [
                [
                    'name' => 'active',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
                [
                    'name' => 'inclusive',
                    'in' => 'query',
                    'required' => false,
                    'schema' => ['type' => 'boolean'],
                ],
            ],
        ],
        'GET /v1/tax_rates/{taxRate}' => ['summary' => 'Retrieve a tax rate'],
        'GET /v1/test_helpers/test_clocks' => [
            'summary' => 'List test clocks',
            'description' => 'Test mode only (live keys get `400`).',
        ],
        'GET /v1/test_helpers/test_clocks/{clock}' => [
            'summary' => 'Retrieve a test clock',
            'description' => 'Test mode only (live keys get `400`).',
        ],
        'GET /v1/webhook_deliveries/{webhookDelivery}' => ['summary' => 'Retrieve a delivery'],
        'GET /v1/webhook_endpoints' => ['summary' => 'List webhook endpoints'],
        'GET /v1/webhook_endpoints/{webhookEndpoint}' => ['summary' => 'Retrieve a webhook endpoint'],
        'GET /v1/webhook_endpoints/{webhookEndpoint}/deliveries' => [
            'summary' => 'List deliveries',
            'query' => [
                [
                    'name' => 'status',
                    'in' => 'query',
                    'required' => false,
                    'schema' => [
                        'type' => 'string',
                        'enum' => ['pending', 'succeeded', 'failed'],
                    ],
                ],
                'event',
            ],
        ],
        'POST /v1/billing/meter_event_adjustments' => [
            'summary' => 'Cancel a meter event',
            'body' => 'MeterEventAdjustmentCreateParams',
            'response' => ['$ref' => '#/components/schemas/MeterEventAdjustment'],
        ],
        'POST /v1/billing/meter_events' => ['summary' => 'Record a meter event', 'body' => 'MeterEventCreateParams'],
        'POST /v1/billing/credit_grants' => ['summary' => 'Create a credit grant', 'description' => 'Grants billing credit to a customer. Credits are applied to invoice lines when the invoice is finalized, before the customer balance. `applicability_config[scope][price_type]` is `metered` (default) or `all` (a deviation: also covers licensed and one-off lines).'],
        'POST /v1/billing/credit_grants/{creditGrant}' => ['summary' => 'Update a credit grant', 'description' => 'Only `expires_at` and `metadata` can change.'],
        'POST /v1/billing/credit_grants/{creditGrant}/expire' => ['summary' => 'Expire a credit grant', 'description' => 'Ends the grant now; the unused balance is written off.'],
        'POST /v1/billing/credit_grants/{creditGrant}/void' => ['summary' => 'Void a credit grant', 'description' => 'Removes the unused balance. Credits already applied to invoices stay applied.'],
        'POST /v1/billing/meters' => ['summary' => 'Create a meter', 'body' => 'BillingMeterCreateParams'],
        'POST /v1/billing/meters/{meter}' => ['summary' => 'Update a meter', 'body' => 'BillingMeterUpdateParams'],
        'POST /v1/billing/meters/{meter}/deactivate' => ['summary' => 'Deactivate a meter'],
        'POST /v1/billing/meters/{meter}/reactivate' => ['summary' => 'Reactivate a meter'],
        'POST /v1/billing_portal/configurations' => [
            'summary' => 'Create a portal configuration',
            'body' => 'BillingPortalConfigurationParams',
        ],
        'POST /v1/billing_portal/configurations/{configuration}' => [
            'summary' => 'Update a portal configuration',
            'body' => 'BillingPortalConfigurationParams',
        ],
        'POST /v1/billing_portal/sessions' => [
            'summary' => 'Create a portal session',
            'description' => 'Returns a one-time portal `url` for the customer.',
            'expand' => ['configuration'],
            'body' => 'BillingPortalSessionCreateParams',
        ],
        'POST /v1/billing_settings' => [
            'summary' => 'Update billing settings',
            'description' => 'Renewal grace window, payment request cadence, dunning schedule, final action, customer email toggles and the renewal reminder lead time for this account and mode.',
            'body' => 'BillingSettingsUpdateParams',
        ],
        'POST /v1/billing/dunning_policies' => [
            'summary' => 'Create a dunning policy',
            'description' => 'Not in Stripe. A collection schedule to assign with `dunning_policy` on a subscription or customer. Precedence: subscription, then customer, then the account billing settings.',
            'body' => 'DunningPolicyCreateParams',
        ],
        'POST /v1/billing/dunning_policies/{dunningPolicy}' => ['summary' => 'Update a dunning policy', 'body' => 'DunningPolicyUpdateParams'],
        'POST /v1/checkout/sessions' => [
            'summary' => 'Create a checkout session',
            'description' => '`mode=subscription`, `mode=payment` or `mode=setup`. The response includes the hosted `url`; for `mode=setup` it is the gateway\'s page where the customer saves a card (Stripe Checkout in setup mode), and the return and the gateway webhook attach it to `customer`.',
            'body' => 'CheckoutSessionCreateParams',
        ],
        'POST /v1/checkout/sessions/{session}/expire' => ['summary' => 'Expire a checkout session'],
        'POST /v1/coupons' => ['summary' => 'Create a coupon', 'body' => 'CouponCreateParams'],
        'POST /v1/coupons/{coupon}' => ['summary' => 'Update a coupon', 'body' => 'CouponUpdateParams'],
        'POST /v1/credit_notes' => ['summary' => 'Create a credit note', 'body' => 'CreditNoteCreateParams'],
        'POST /v1/credit_notes/{note}' => ['summary' => 'Update a credit note', 'body' => 'CreditNoteUpdateParams'],
        'POST /v1/credit_notes/{note}/void' => [
            'summary' => 'Void a credit note',
            'description' => 'Only for a credit note that reduced the amount due of a still open invoice (`credit_note_not_voidable` otherwise).',
        ],
        'POST /v1/customers' => ['summary' => 'Create a customer', 'body' => 'CustomerCreateParams'],
        'POST /v1/customers/{customer}' => [
            'summary' => 'Update a customer',
            'description' => '`balance` cannot be updated here (use balance transactions); the currency cannot change once set.',
            'body' => 'CustomerUpdateParams',
        ],
        'POST /v1/customers/{customer}/balance_transactions' => [
            'summary' => 'Create a balance transaction',
            'body' => 'BalanceTransactionCreateParams',
        ],
        'POST /v1/customers/{customer}/balance_transactions/{transaction}' => [
            'summary' => 'Update a balance transaction',
            'body' => 'BalanceTransactionUpdateParams',
        ],
        'POST /v1/customers/{customer}/tax_ids' => [
            'summary' => 'Create a tax ID',
            'description' => 'At most 5 per customer.',
            'body' => 'TaxIdCreateParams',
        ],
        'POST /v1/entitlements/features' => [
            'summary' => 'Create a feature',
            'description' => '`lookup_key` is unique per account and mode and cannot be changed later.',
            'body' => 'FeatureCreateParams',
        ],
        'POST /v1/entitlements/features/{feature}' => [
            'summary' => 'Update a feature',
            'description' => 'Archive with `active=false`: customers lose the feature right away and it cannot be attached to products.',
            'body' => 'FeatureUpdateParams',
        ],
        'POST /v1/events/{event}/resend' => [
            'summary' => 'Resend an event to one endpoint',
            'description' => 'Up to 30 days after the event.',
            'body' => 'EventResendParams',
        ],
        'POST /v1/invoiceitems' => ['summary' => 'Create an invoice item', 'body' => 'InvoiceItemCreateParams'],
        'POST /v1/invoiceitems/{item}' => ['summary' => 'Update an invoice item', 'body' => 'InvoiceItemUpdateParams'],
        'POST /v1/invoices' => ['summary' => 'Create a draft invoice', 'body' => 'InvoiceCreateParams'],
        'POST /v1/invoices/create_preview' => [
            'summary' => 'Preview an invoice',
            'description' => 'Same as GET /v1/invoices/upcoming with a request body. Nothing is stored: the preview `id` (`upcoming_in_...`) is new on every call.',
            'body' => 'InvoicePreviewParams',
            'body_required' => false,
        ],
        'POST /v1/invoices/{invoice}' => ['summary' => 'Update a draft invoice', 'body' => 'InvoiceUpdateParams'],
        'POST /v1/invoices/{invoice}/add_lines' => ['summary' => 'Add lines to a draft invoice', 'body' => 'InvoiceAddLinesParams'],
        'POST /v1/invoices/{invoice}/finalize' => [
            'summary' => 'Finalize an invoice',
            'description' => 'Draft to open: numbers the invoice and, for charge_automatically, emits `invoice.payment_requested`.',
            'body' => 'InvoiceFinalizeParams',
            'body_required' => false,
        ],
        'POST /v1/invoices/{invoice}/lines/{line}' => ['summary' => 'Update a draft invoice line', 'body' => 'InvoiceLineUpdateParams'],
        'POST /v1/invoices/{invoice}/mark_uncollectible' => ['summary' => 'Mark an invoice uncollectible'],
        'POST /v1/invoices/{invoice}/pay' => [
            'summary' => 'Report a collected payment',
            'description' => 'The platform never moves money: call this after **you** charged the customer. Marks the invoice `paid` (or partially paid when `amount` is smaller than `amount_remaining`), stops payment requests and returns a subscription to `active` when nothing else is overdue. Works on `open` and `uncollectible` invoices; `draft` is `invoice_not_open`, `paid` is `invoice_already_paid`, `void` is `invoice_not_payable`. Reporting a `payment_reference` already recorded on the invoice returns the invoice unchanged.',
            'body' => 'InvoicePayParams',
            'body_required' => false,
        ],
        'POST /v1/invoices/{invoice}/payment_failed' => [
            'summary' => 'Report a failed charge attempt',
            'description' => 'Counts as a failed attempt for dunning (emits `invoice.payment_failed`); the invoice stays open and requests continue on schedule.',
            'body' => 'InvoicePaymentFailedParams',
            'body_required' => false,
        ],
        'POST /v1/invoices/{invoice}/remove_lines' => [
            'summary' => 'Remove lines from a draft invoice',
            'body' => 'InvoiceRemoveLinesParams',
        ],
        'POST /v1/invoices/{invoice}/request_payment' => [
            'summary' => 'Re-emit invoice.payment_requested now',
            'description' => 'Open charge_automatically invoices only; the grace and dunning schedule is unchanged.',
        ],
        'POST /v1/invoices/{invoice}/send' => [
            'summary' => 'Send an invoice to the customer',
            'description' => 'Emits `invoice.sent` so the customer can pay at the hosted link.',
        ],
        'POST /v1/invoices/{invoice}/update_lines' => [
            'summary' => 'Update lines of a draft invoice',
            'body' => 'InvoiceUpdateLinesParams',
        ],
        'POST /v1/invoices/{invoice}/void' => ['summary' => 'Void an invoice'],
        'POST /v1/payment_links' => [
            'summary' => 'Create a payment link',
            'description' => 'Only subscription prices are supported. Opening the returned `url` creates a Checkout Session and redirects to it.',
            'body' => 'PaymentLinkCreateParams',
        ],
        'POST /v1/payment_links/{paymentLink}' => [
            'summary' => 'Update a payment link',
            'description' => 'Line items can only change quantity and adjustable_quantity of existing items (by id).',
            'body' => 'PaymentLinkUpdateParams',
        ],
        'POST /v1/payment_gateways' => [
            'summary' => 'Connect a payment gateway',
            'description' => 'Stores your own credentials for an installed driver, encrypted. They are never returned: responses carry masked hints.',
            'body' => 'PaymentGatewayCreateParams',
        ],
        'POST /v1/payment_gateways/{paymentGateway}' => ['summary' => 'Update a payment gateway', 'body' => 'PaymentGatewayUpdateParams'],
        'POST /v1/payment_gateways/{paymentGateway}/register_webhook' => [
            'summary' => 'Register the webhook at the gateway',
            'description' => 'Creates (or replaces) the webhook endpoint at the gateway with the connection credentials and stores its credential. `400 webhook_registration_failed` with the reason, which is also stored in `webhook_registration.error`. Needs a public https webhook URL.',
        ],
        'POST /v1/payment_methods' => [
            'summary' => 'Create a payment method from a provider token',
            'description' => 'Stores the provider token and display details only, never card numbers. Attach it to a customer with `/attach`.',
            'body' => 'PaymentMethodCreateParams',
        ],
        'POST /v1/payment_methods/{payment_method}' => ['summary' => 'Update a payment method', 'body' => 'PaymentMethodUpdateParams'],
        'POST /v1/payment_methods/{payment_method}/attach' => [
            'summary' => 'Attach a payment method to a customer',
            'description' => 'A payment method that was detached cannot be attached again. At most 50 per customer.',
            'body' => 'PaymentMethodAttachParams',
        ],
        'POST /v1/payment_methods/{payment_method}/detach' => [
            'summary' => 'Detach a payment method from its customer',
            'description' => 'Final. Clears it as the customer\'s and the subscriptions\' default payment method.',
        ],
        'POST /v1/payments' => [
            'summary' => 'Start a customer-present payment',
            'description' => 'Asks a payment gateway for a payment page for an open invoice; send the customer to `redirect_url`. The result is verified server-to-server (return or signed webhook). Without a gateway able to collect it: 400 `payment_gateway_unavailable` (report the payment with POST /v1/invoices/{id}/pay instead).',
            'body' => 'PaymentCreateParams',
        ],
        'POST /v1/payments/{payment}/refunds' => [
            'summary' => 'Record or issue a refund',
            'description' => "With `reference`: records a refund you issued at your processor. Without it: issues the refund through the payment's gateway when that gateway has the refunds capability. Succeeded payments and amount_mismatch payments whose money was kept (provider_details.reported_amount) can be refunded; the latter up to the reported amount, in the reported currency.",
            'body' => 'RefundCreateParams',
        ],
        'POST /v1/payments/{payment}/refunds/{refund}' => [
            'summary' => 'Update a refund status',
            'description' => 'Reports the outcome of a `pending` refund, or that a `succeeded` one bounced (`failed` or `canceled`): the amount counts as refundable again, `requires_refund_at` is set again when billing never kept the payment, and an issued credit note naming the refund turns that share into customer balance credit. Refunds that the gateway issued or reported (`issued_via` `gateway` or `mirrored`) of a connection with the `refund_webhooks` capability (Stripe, PayPal) only change from its webhooks, also while pending: 400 `refund_managed_by_gateway`; ones you recorded there (`issued_via` `recorded`) are yours to change. A `failed` or `canceled` refund answers 409.',
            'body' => 'RefundUpdateParams',
        ],
        'POST /v1/prices' => ['summary' => 'Create a price', 'body' => 'PriceCreateParams'],
        'POST /v1/prices/{price}' => ['summary' => 'Update a price', 'body' => 'PriceUpdateParams'],
        'POST /v1/products' => ['summary' => 'Create a product', 'body' => 'ProductCreateParams'],
        'POST /v1/products/{product}' => ['summary' => 'Update a product', 'body' => 'ProductUpdateParams'],
        'POST /v1/products/{product}/features' => [
            'summary' => 'Attach a feature to a product',
            'body' => 'ProductFeatureCreateParams',
        ],
        'POST /v1/promotion_codes' => ['summary' => 'Create a promotion code', 'body' => 'PromotionCodeCreateParams'],
        'POST /v1/promotion_codes/{promotionCode}' => ['summary' => 'Update a promotion code', 'body' => 'PromotionCodeUpdateParams'],
        'POST /v1/reporting/report_runs' => [
            'summary' => 'Create a report run',
            'description' => 'Queues a job that writes a CSV. The response is usually `pending`; poll the run or wait for `reporting.report_run.succeeded` / `reporting.report_run.failed`.',
            'body' => 'ReportRunCreateParams',
        ],
        'POST /v1/subscription_items' => ['summary' => 'Add a subscription item', 'body' => 'SubscriptionItemCreateParams'],
        'POST /v1/subscription_items/{subscriptionItem}' => [
            'summary' => 'Update a subscription item',
            'body' => 'SubscriptionItemUpdateParams',
        ],
        'POST /v1/subscription_items/{subscriptionItem}/usage_records' => [
            'summary' => 'Create a usage record (legacy)',
            'description' => 'For metered items not billed from a meter; meter-based items answer 400 and must use meter events.',
            'body' => 'UsageRecordCreateParams',
        ],
        'POST /v1/subscription_schedules' => [
            'summary' => 'Create a subscription schedule',
            'body' => 'SubscriptionScheduleCreateParams',
        ],
        'POST /v1/subscription_schedules/{subscriptionSchedule}' => [
            'summary' => 'Update a subscription schedule',
            'description' => 'The current phase\'s start_date cannot change.',
            'body' => 'SubscriptionScheduleUpdateParams',
        ],
        'POST /v1/subscription_schedules/{subscriptionSchedule}/cancel' => [
            'summary' => 'Cancel a schedule and its subscription',
            'body' => 'SubscriptionScheduleCancelParams',
            'body_required' => false,
        ],
        'POST /v1/subscription_schedules/{subscriptionSchedule}/release' => [
            'summary' => 'Release a schedule',
            'description' => 'Detaches the subscription and keeps it running.',
            'body' => 'SubscriptionScheduleReleaseParams',
            'body_required' => false,
        ],
        'POST /v1/subscriptions' => [
            'summary' => 'Create a subscription',
            'description' => 'With `payment_behavior=default_incomplete` (default) the subscription is `incomplete` until its first invoice is reported paid (`POST /v1/invoices/{id}/pay`); unpaid after `incomplete_expiry_hours` it becomes `incomplete_expired`. With `allow_incomplete` it is `active` immediately.',
            'body' => 'SubscriptionCreateParams',
        ],
        'POST /v1/subscriptions/{subscription}' => ['summary' => 'Update a subscription', 'body' => 'SubscriptionUpdateParams'],
        'POST /v1/subscriptions/{subscription}/pause' => [
            'summary' => 'Pause a subscription',
            'description' => 'Active or trialing only (`409 subscription_not_pausable` otherwise). Full freeze until resume: no period rolls, invoices, schedule phase changes, notices or payment requests/dunning on its open invoices. The unused rest of the paid period is credited as a pending proration (unless `proration_behavior=none`).',
            'body' => 'SubscriptionPauseParams',
            'body_required' => false,
        ],
        'POST /v1/subscriptions/{subscription}/resume' => [
            'summary' => 'Resume a paused subscription',
            'description' => 'Starts a new period at the resume moment and invoices it at once (minus the pause credit). Frozen open invoices resume collection with their grace/dunning timeline shifted by the paused time.',
            'body' => 'SubscriptionResumeParams',
            'body_required' => false,
        ],
        'POST /v1/tax_rates' => ['summary' => 'Create a tax rate', 'body' => 'TaxRateCreateParams'],
        'POST /v1/tax_rates/{taxRate}' => [
            'summary' => 'Update a tax rate',
            'description' => '`percentage` and `inclusive` are fixed.',
            'body' => 'TaxRateUpdateParams',
        ],
        'POST /v1/test_helpers/test_clocks' => [
            'summary' => 'Create a test clock',
            'description' => 'Test mode only (live keys get `400`).',
            'body' => 'TestClockCreateParams',
        ],
        'POST /v1/test_helpers/test_clocks/{clock}/advance' => [
            'summary' => 'Advance a test clock',
            'description' => 'Moves frozen_time forward and replays the billing engine synchronously for the attached customers (renewals, payment requests, dunning), then emits `test_helpers.test_clock.advanced`.

Test mode only (live keys get `400`).',
            'body' => 'TestClockAdvanceParams',
        ],
        'POST /v1/webhook_deliveries/{webhookDelivery}/resend' => ['summary' => 'Resend a delivery'],
        'POST /v1/webhook_endpoints' => [
            'summary' => 'Create a webhook endpoint',
            'description' => 'The response carries `secret` (whsec_...), shown only here, on rotate_secret and when the URL changes. At most 16 endpoints per account and mode.',
            'body' => 'WebhookEndpointCreateParams',
        ],
        'POST /v1/webhook_endpoints/{webhookEndpoint}' => [
            'summary' => 'Update a webhook endpoint',
            'body' => 'WebhookEndpointUpdateParams',
        ],
        'POST /v1/webhook_endpoints/{webhookEndpoint}/rotate_secret' => [
            'summary' => 'Rotate the signing secret',
            'description' => 'Returns the new secret once. Until the old one expires every request carries both `v1` signatures.',
            'body' => 'RotateSecretParams',
            'body_required' => false,
        ],
        'POST /v1/webhook_endpoints/{webhookEndpoint}/test' => ['summary' => 'Send a test.webhook event'],
    ],
];
