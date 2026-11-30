<?php

// Object and request-body schemas (components.schemas). Fields found in the code but missing here are added as {}.

return [
    'Error' => [
        'type' => 'object',
        'properties' => [
            'error' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['invalid_request_error', 'idempotency_error', 'api_error'],
                    ],
                    'code' => [
                        'type' => ['string', 'null'],
                        'description' => 'Machine readable code, e.g. parameter_invalid, parameter_missing, parameter_unknown, resource_missing, state_conflict, api_key_invalid, api_key_permission_denied, idempotency_key_mismatch, idempotency_key_in_use, rate_limit.',
                    ],
                    'message' => ['type' => 'string'],
                    'param' => [
                        'type' => ['string', 'null'],
                        'description' => 'The offending parameter, when there is one.',
                    ],
                ],
                'required' => ['type', 'message'],
            ],
        ],
        'required' => ['error'],
        'example' => [
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'parameter_invalid',
                'message' => 'The amount must be an integer.',
                'param' => 'amount',
            ],
        ],
    ],
    'ListObject' => [
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['list'],
            ],
            'data' => [
                'type' => 'array',
                'items' => ['type' => 'object'],
            ],
            'has_more' => ['type' => 'boolean'],
            'url' => ['type' => 'string'],
        ],
        'required' => ['object', 'data', 'has_more', 'url'],
        'description' => 'Cursor-paginated list, newest first. Page with starting_after / ending_before.',
    ],
    'SearchResult' => [
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['search_result'],
            ],
            'data' => [
                'type' => 'array',
                'items' => ['type' => 'object'],
            ],
            'has_more' => ['type' => 'boolean'],
            'next_page' => [
                'type' => ['string', 'null'],
                'description' => 'Pass back as `page` to fetch the next page.',
            ],
            'url' => ['type' => 'string'],
        ],
        'required' => ['object', 'data', 'has_more'],
    ],
    'DeletedObject' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string'],
            'object' => ['type' => 'string'],
            'deleted' => [
                'type' => 'boolean',
                'enum' => [true],
            ],
        ],
        'required' => ['id', 'object', 'deleted'],
    ],
    'Metadata' => [
        'type' => 'object',
        'additionalProperties' => ['type' => 'string', 'maxLength' => 500],
        'maxProperties' => 50,
        'description' => 'Flat string map: at most 50 keys, keys up to 40 characters, values up to 500. On update keys merge; an empty value removes a key and an empty map clears all.',
    ],
    'Address' => [
        'type' => 'object',
        'properties' => [
            'line1' => [
                'type' => ['string', 'null'],
                'maxLength' => 200,
            ],
            'line2' => [
                'type' => ['string', 'null'],
                'maxLength' => 200,
            ],
            'city' => [
                'type' => ['string', 'null'],
                'maxLength' => 100,
            ],
            'state' => [
                'type' => ['string', 'null'],
                'maxLength' => 100,
            ],
            'postal_code' => [
                'type' => ['string', 'null'],
                'maxLength' => 30,
            ],
            'country' => [
                'type' => ['string', 'null'],
                'description' => 'ISO 3166-1 alpha-2. Requests accept any case and unknown codes are rejected with parameter_invalid; the stored value is uppercase.',
                'minLength' => 2,
                'maxLength' => 2,
            ],
        ],
    ],
    'Period' => [
        'type' => 'object',
        'properties' => [
            'start' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'end' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
        ],
    ],
    'UsageOrigin' => [
        'type' => ['object', 'null'],
        'description' => 'Where the quantity of a metered line came from (null on other lines). The events counted are those with a timestamp in [start, end) that were received by computed_at and not cancelled at that time.',
        'properties' => [
            'source' => ['type' => 'string', 'enum' => ['meter', 'usage_records']],
            'meter' => ['type' => ['string', 'null'], 'description' => 'Billing meter id; null for legacy usage records.'],
            'aggregation' => ['type' => 'string', 'description' => 'The meter formula (sum, count, last) or the price aggregate_usage for usage records.'],
            'start' => ['type' => 'integer', 'format' => 'unix-time'],
            'end' => ['type' => 'integer', 'format' => 'unix-time'],
            'events' => ['type' => 'integer', 'description' => 'Meter events or usage records counted.'],
            'value' => ['type' => 'string', 'description' => 'The raw aggregate as a decimal string (may be negative for sum meters; the quantity is clamped at 0 and rounded).'],
            'quantity' => ['type' => 'integer'],
            'billed_on_item' => ['type' => ['string', 'null'], 'description' => 'Set when the customer\'s usage on this meter bills on an earlier subscription item, so this line counts none.'],
            'computed_at' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'DiscountParam' => [
        'type' => 'object',
        'properties' => [
            'coupon' => ['type' => 'string'],
            'promotion_code' => ['type' => 'string'],
        ],
        'description' => 'Exactly one of coupon or promotion_code.',
    ],
    'CustomField' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 40],
            'value' => ['type' => 'string', 'maxLength' => 140],
        ],
        'required' => ['name', 'value'],
    ],
    'TaxAmount' => [
        'type' => 'object',
        'properties' => [
            'amount' => ['type' => 'integer'],
            'tax_behavior' => [
                'type' => 'string',
                'enum' => ['inclusive', 'exclusive'],
            ],
            'taxable_amount' => [
                'type' => ['integer', 'null'],
            ],
            'tax_rate_details' => [
                'type' => 'object',
                'properties' => [
                    'tax_rate' => ['type' => 'string'],
                ],
            ],
        ],
    ],
    'Customer' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'cus_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['customer'],
            ],
            'livemode' => ['type' => 'boolean'],
            'external_id' => [
                'type' => ['string', 'null'],
            ],
            'email' => [
                'type' => ['string', 'null'],
            ],
            'name' => [
                'type' => ['string', 'null'],
            ],
            'phone' => [
                'type' => ['string', 'null'],
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'individual_name' => [
                'type' => ['string', 'null'],
            ],
            'business_name' => [
                'type' => ['string', 'null'],
            ],
            'address' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Address'],
                    ['type' => 'null'],
                ],
            ],
            'shipping' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'name' => ['type' => 'string'],
                    'phone' => [
                        'type' => ['string', 'null'],
                    ],
                    'address' => ['$ref' => '#/components/schemas/Address'],
                ],
            ],
            'preferred_locales' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'balance' => [
                'type' => 'integer',
                'description' => 'Negative = credit applied to the next invoice; positive = amount owed.',
            ],
            'delinquent' => ['type' => 'boolean'],
            'tax_exempt' => [
                'type' => ['string', 'null'],
                'enum' => ['none', 'exempt', 'reverse', null],
            ],
            'invoice_prefix' => [
                'type' => ['string', 'null'],
            ],
            'dunning_policy' => ['type' => ['string', 'null'], 'description' => 'Not in Stripe. Dunning policy for this customer\'s subscriptions that have none of their own.'],
            'next_invoice_sequence' => [
                'type' => ['integer', 'null'],
            ],
            'invoice_settings' => [
                'type' => 'object',
                'properties' => [
                    'custom_fields' => [
                        'type' => ['array', 'null'],
                        'items' => ['$ref' => '#/components/schemas/CustomField'],
                    ],
                    'default_payment_method' => [
                        'type' => ['string', 'null'],
                    ],
                    'footer' => [
                        'type' => ['string', 'null'],
                    ],
                    'rendering_options' => [
                        'type' => ['object', 'null'],
                        'properties' => [
                            'amount_tax_display' => [
                                'type' => ['string', 'null'],
                                'enum' => ['exclude_tax', 'include_inclusive_tax', null],
                            ],
                        ],
                    ],
                ],
            ],
            'test_clock' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/TestClock'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full TestClock object when expanded.',
            ],
            'tax_ids' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/TaxId'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
                'description' => 'Only present with expand[]=tax_ids.',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'livemode', 'balance', 'metadata', 'created'],
    ],
    'CustomerCreateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 256],
            'email' => ['type' => 'string', 'maxLength' => 512],
            'phone' => ['type' => 'string', 'maxLength' => 20],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'individual_name' => ['type' => 'string', 'maxLength' => 150],
            'business_name' => ['type' => 'string', 'maxLength' => 150],
            'external_id' => [
                'type' => 'string',
                'maxLength' => 255,
                'description' => 'Your own id for this customer (searchable, list filter).',
            ],
            'address' => ['$ref' => '#/components/schemas/Address'],
            'shipping' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'maxLength' => 256],
                    'phone' => ['type' => 'string', 'maxLength' => 20],
                    'address' => ['$ref' => '#/components/schemas/Address'],
                ],
            ],
            'preferred_locales' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'maxLength' => 20],
                'maxItems' => 10,
            ],
            'tax_exempt' => [
                'type' => 'string',
                'enum' => ['none', 'exempt', 'reverse'],
            ],
            'invoice_prefix' => [
                'type' => 'string',
                'pattern' => '^[A-Z0-9]{1,12}$',
                'description' => 'Unique per account. Stored for Stripe parity only: invoice numbers use the account-wide prefix and sequence.',
            ],
            'dunning_policy' => ['type' => 'string', 'description' => 'Not in Stripe. A dunning policy id; empty to unset.'],
            'next_invoice_sequence' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Stored for Stripe parity only; not used for invoice numbering.'],
            'invoice_settings' => [
                'type' => 'object',
                'properties' => [
                    'custom_fields' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/CustomField'],
                        'maxItems' => 4,
                    ],
                    'default_payment_method' => ['type' => 'string', 'maxLength' => 255],
                    'footer' => ['type' => 'string', 'maxLength' => 5000],
                    'rendering_options' => [
                        'type' => 'object',
                        'properties' => [
                            'amount_tax_display' => [
                                'type' => 'string',
                                'enum' => ['exclude_tax', 'include_inclusive_tax'],
                            ],
                        ],
                    ],
                ],
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'balance' => ['type' => 'integer', 'description' => 'Initial balance (create only).'],
            'test_clock' => [
                'type' => 'string',
                'description' => 'Attach a test clock (test mode only, create only).',
            ],
        ],
    ],
    'CustomerUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 256],
            'email' => ['type' => 'string', 'maxLength' => 512],
            'phone' => ['type' => 'string', 'maxLength' => 20],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'individual_name' => ['type' => 'string', 'maxLength' => 150],
            'business_name' => ['type' => 'string', 'maxLength' => 150],
            'external_id' => [
                'type' => 'string',
                'maxLength' => 255,
                'description' => 'Your own id for this customer (searchable, list filter).',
            ],
            'address' => ['$ref' => '#/components/schemas/Address'],
            'shipping' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'maxLength' => 256],
                    'phone' => ['type' => 'string', 'maxLength' => 20],
                    'address' => ['$ref' => '#/components/schemas/Address'],
                ],
            ],
            'preferred_locales' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'maxLength' => 20],
                'maxItems' => 10,
            ],
            'tax_exempt' => [
                'type' => 'string',
                'enum' => ['none', 'exempt', 'reverse'],
            ],
            'invoice_prefix' => [
                'type' => 'string',
                'pattern' => '^[A-Z0-9]{1,12}$',
                'description' => 'Unique per account. Stored for Stripe parity only: invoice numbers use the account-wide prefix and sequence.',
            ],
            'dunning_policy' => ['type' => 'string', 'description' => 'Not in Stripe. A dunning policy id; empty to unset.'],
            'next_invoice_sequence' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Stored for Stripe parity only; not used for invoice numbering.'],
            'invoice_settings' => [
                'type' => 'object',
                'properties' => [
                    'custom_fields' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/CustomField'],
                        'maxItems' => 4,
                    ],
                    'default_payment_method' => ['type' => 'string', 'maxLength' => 255],
                    'footer' => ['type' => 'string', 'maxLength' => 5000],
                    'rendering_options' => [
                        'type' => 'object',
                        'properties' => [
                            'amount_tax_display' => [
                                'type' => 'string',
                                'enum' => ['exclude_tax', 'include_inclusive_tax'],
                            ],
                        ],
                    ],
                ],
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'TaxId' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'txi_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['tax_id'],
            ],
            'country' => [
                'type' => ['string', 'null'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'customer' => ['type' => 'string'],
            'livemode' => ['type' => 'boolean'],
            'type' => ['type' => 'string', 'example' => 'eu_vat'],
            'value' => ['type' => 'string'],
            'verification' => [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string'],
                    'verified_address' => [
                        'type' => ['string', 'null'],
                    ],
                    'verified_name' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
        ],
    ],
    'TaxIdCreateParams' => [
        'type' => 'object',
        'properties' => [
            'type' => ['type' => 'string', 'pattern' => '^[a-z_]{2,40}$', 'example' => 'eu_vat'],
            'value' => ['type' => 'string', 'maxLength' => 255],
        ],
        'required' => ['type', 'value'],
    ],
    'CreditGrant' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'credgr_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['billing.credit_grant']],
            'livemode' => ['type' => 'boolean'],
            'amount' => ['$ref' => '#/components/schemas/CreditMonetaryAmount'],
            'applicability_config' => [
                'type' => 'object',
                'properties' => [
                    'scope' => [
                        'type' => 'object',
                        'properties' => ['price_type' => ['type' => 'string', 'enum' => ['metered', 'all'], 'description' => '`all` is an extension: Stripe only has `metered`.']],
                    ],
                ],
            ],
            'category' => ['type' => 'string', 'enum' => ['paid', 'promotional']],
            'customer' => [
                'oneOf' => [['type' => 'string'], ['$ref' => '#/components/schemas/Customer']],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'effective_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'expires_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'name' => ['type' => ['string', 'null']],
            'priority' => ['type' => 'integer', 'description' => '0-100, lower is used first.'],
            'test_clock' => ['type' => ['string', 'null']],
            'voided_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'updated' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'CreditMonetaryAmount' => [
        'type' => 'object',
        'properties' => [
            'type' => ['type' => 'string', 'enum' => ['monetary']],
            'monetary' => [
                'type' => 'object',
                'properties' => [
                    'currency' => ['type' => 'string', 'description' => 'Lowercase ISO 4217 code.', 'example' => 'usd'],
                    'value' => ['type' => 'integer', 'description' => 'Smallest currency unit.'],
                ],
            ],
        ],
    ],
    'DunningPolicy' => [
        'type' => 'object',
        'description' => 'Not in Stripe. A collection schedule for a subscription (its dunning_policy) or a customer (applies to all their subscriptions without one); otherwise the account billing settings apply.',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'dunp_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['billing.dunning_policy']],
            'livemode' => ['type' => 'boolean'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'name' => ['type' => 'string'],
            'renewal_grace_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 168],
            'payment_request_interval_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48],
            'dunning_retry_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60], 'maxItems' => 8, 'description' => 'Strictly ascending days after the grace window.'],
            'dunning_max_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
            'final_action' => ['type' => 'string', 'enum' => ['cancel', 'unpaid', 'keep_past_due']],
            'mark_uncollectible' => ['type' => 'boolean'],
            'access_cutoff_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 90, 'description' => 'Days after dunning starts when the subscription loses entitlements while payment requests continue (status stays past_due, access_suspended_at is set). Below dunning_max_days; null = access lasts until the final action.'],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
        'required' => ['id', 'object', 'name'],
    ],
    'DunningPolicyCreateParams' => [
        'type' => 'object',
        'description' => 'Fields left out take the account billing settings at the time of creation.',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 100],
            'renewal_grace_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 168],
            'payment_request_interval_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48],
            'dunning_retry_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60], 'maxItems' => 8, 'description' => 'Strictly ascending days after the grace window.'],
            'dunning_max_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
            'final_action' => ['type' => 'string', 'enum' => ['cancel', 'unpaid', 'keep_past_due']],
            'mark_uncollectible' => ['type' => 'boolean'],
            'access_cutoff_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 90, 'description' => 'Days after dunning starts when the subscription loses entitlements while payment requests continue (status stays past_due, access_suspended_at is set). Below dunning_max_days; null = access lasts until the final action.'],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
        'required' => ['name'],
    ],
    'DunningPolicyUpdateParams' => [
        'type' => 'object',
        'description' => 'Only the fields you send change. Invoices already in collection keep their grace end and dunning start; later steps follow the new schedule.',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 100],
            'renewal_grace_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 168],
            'payment_request_interval_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48],
            'dunning_retry_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60], 'maxItems' => 8, 'description' => 'Strictly ascending days after the grace window.'],
            'dunning_max_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
            'final_action' => ['type' => 'string', 'enum' => ['cancel', 'unpaid', 'keep_past_due']],
            'mark_uncollectible' => ['type' => 'boolean'],
            'access_cutoff_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 90, 'description' => 'Days after dunning starts when the subscription loses entitlements while payment requests continue (status stays past_due, access_suspended_at is set). Below dunning_max_days; null = access lasts until the final action.'],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
    ],
    'UsageCorrection' => [
        'type' => 'object',
        'description' => 'Not in Stripe. A finalized metered line whose usage changed afterwards, found by billing:usage:reconcile.',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'uscor_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['billing.usage_correction']],
            'livemode' => ['type' => 'boolean'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'customer' => ['type' => 'string'],
            'subscription' => ['type' => ['string', 'null']],
            'invoice' => ['type' => 'string', 'description' => 'The finalized invoice whose line changed.'],
            'invoice_line_item' => ['type' => 'string'],
            'meter' => ['type' => 'string'],
            'price' => ['type' => ['string', 'null']],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'quantity_before' => ['type' => 'integer', 'description' => 'What the line stood at: its quantity, or the previous correction.'],
            'quantity_after' => ['type' => 'integer'],
            'amount' => ['type' => 'integer', 'description' => 'Price of quantity_after minus price of quantity_before; negative for a credit.'],
            'currency' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => ['invoiced', 'recorded']],
            'invoice_item' => ['type' => ['string', 'null'], 'description' => 'The pending item that puts the difference on the next invoice (invoiced only).'],
        ],
        'required' => ['id', 'object', 'amount'],
    ],
    'CreditBalanceTransaction' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'credtxn_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['billing.credit_balance_transaction']],
            'livemode' => ['type' => 'boolean'],
            'type' => ['type' => 'string', 'enum' => ['credit', 'debit']],
            'credit' => ['type' => ['object', 'null'], 'description' => '`type` is `credits_granted`, `credits_application_invoice_voided` or `credits_application_credit_note` (credit given back by a credit note line).'],
            'debit' => ['type' => ['object', 'null'], 'description' => '`type` is `credits_applied`, `credits_expired`, `credits_voided` or `credits_credit_note_voided` (a voided credit note takes back what it restored).'],
            'credit_grant' => ['type' => 'string'],
            'customer' => ['type' => 'string'],
            'effective_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'test_clock' => ['type' => ['string', 'null']],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'CreditBalanceSummary' => [
        'type' => 'object',
        'properties' => [
            'object' => ['type' => 'string', 'enum' => ['billing.credit_balance_summary']],
            'balances' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'available_balance' => ['$ref' => '#/components/schemas/CreditMonetaryAmount'],
                        'ledger_balance' => ['$ref' => '#/components/schemas/CreditMonetaryAmount'],
                    ],
                ],
            ],
            'customer' => ['type' => 'string'],
            'livemode' => ['type' => 'boolean'],
        ],
    ],
    'CustomerBalanceTransaction' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'cbtxn_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['customer_balance_transaction'],
            ],
            'livemode' => ['type' => 'boolean'],
            'type' => [
                'type' => 'string',
                'description' => 'adjustment, applied_to_invoice, credit_note, initial, ...',
            ],
            'amount' => ['type' => 'integer'],
            'ending_balance' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'credit_note' => [
                'type' => ['string', 'null'],
            ],
            'metadata' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Metadata'],
                    ['type' => 'null'],
                ],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'BalanceTransactionCreateParams' => [
        'type' => 'object',
        'properties' => [
            'amount' => [
                'type' => 'integer',
                'description' => 'Negative credits the customer, positive debits.',
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'description' => ['type' => 'string', 'maxLength' => 350],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['amount', 'currency'],
    ],
    'BalanceTransactionUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'description' => ['type' => 'string', 'maxLength' => 350],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'Product' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'prod_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['product'],
            ],
            'active' => ['type' => 'boolean'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'default_price' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Price'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Price object when expanded.',
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'images' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'livemode' => ['type' => 'boolean'],
            'marketing_features' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'name' => ['type' => 'string'],
            'statement_descriptor' => [
                'type' => ['string', 'null'],
            ],
            'unit_label' => [
                'type' => ['string', 'null'],
            ],
            'updated' => ['type' => 'integer', 'format' => 'unix-time'],
            'url' => [
                'type' => ['string', 'null'],
            ],
        ],
        'required' => ['id', 'object', 'active', 'name'],
    ],
    'ProductCreateParams' => [
        'type' => 'object',
        'properties' => [
            'id' => [
                'type' => 'string',
                'pattern' => '^[A-Za-z0-9_-]{1,40}$',
                'description' => 'Custom id.',
            ],
            'name' => ['type' => 'string'],
            'active' => ['type' => 'boolean'],
            'description' => ['type' => 'string'],
            'images' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'marketing_features' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
            'statement_descriptor' => ['type' => 'string'],
            'unit_label' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'default_price_data' => [
                'type' => 'object',
                'properties' => [
                    'currency' => [
                        'type' => 'string',
                        'description' => 'Lowercase ISO 4217 code.',
                        'minLength' => 3,
                        'maxLength' => 3,
                        'example' => 'usd',
                    ],
                    'unit_amount' => ['type' => 'integer'],
                    'unit_amount_decimal' => ['type' => 'string'],
                    'recurring' => [
                        'type' => 'object',
                        'properties' => [
                            'interval' => [
                                'type' => 'string',
                                'enum' => ['day', 'week', 'month', 'year'],
                            ],
                            'interval_count' => ['type' => 'integer'],
                        ],
                    ],
                    'tax_behavior' => [
                        'type' => 'string',
                        'enum' => ['inclusive', 'exclusive', 'unspecified'],
                    ],
                ],
            ],
        ],
        'required' => ['name'],
    ],
    'ProductUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'active' => ['type' => 'boolean'],
            'description' => ['type' => 'string'],
            'images' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'marketing_features' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
            'statement_descriptor' => ['type' => 'string'],
            'unit_label' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'default_price' => ['type' => 'string', 'description' => 'Price id.'],
        ],
    ],
    'Price' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'price_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['price'],
            ],
            'active' => ['type' => 'boolean'],
            'billing_scheme' => [
                'type' => 'string',
                'enum' => ['per_unit', 'tiered'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'livemode' => ['type' => 'boolean'],
            'lookup_key' => [
                'type' => ['string', 'null'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'nickname' => [
                'type' => ['string', 'null'],
            ],
            'product' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Product'],
                ],
                'description' => 'Id, or the full Product object when expanded.',
            ],
            'recurring' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'aggregate_usage' => [
                        'type' => ['string', 'null'],
                        'enum' => ['sum', 'last_during_period', 'last_ever', 'max', null],
                        'description' => 'How usage records are aggregated (legacy metered prices without a meter); null otherwise.',
                    ],
                    'interval' => [
                        'type' => 'string',
                        'enum' => ['day', 'week', 'month', 'year'],
                    ],
                    'interval_count' => ['type' => 'integer', 'minimum' => 1],
                    'meter' => [
                        'type' => ['string', 'null'],
                        'description' => 'Billing meter id (mtr_) for metered prices.',
                    ],
                    'trial_period_days' => [
                        'type' => ['integer', 'null'],
                    ],
                    'usage_type' => [
                        'type' => 'string',
                        'enum' => ['licensed', 'metered'],
                    ],
                ],
            ],
            'tax_behavior' => [
                'type' => 'string',
                'enum' => ['inclusive', 'exclusive', 'unspecified'],
            ],
            'tiers_mode' => [
                'type' => ['string', 'null'],
                'enum' => ['graduated', 'volume', null],
            ],
            'transform_quantity' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'divide_by' => ['type' => 'integer'],
                    'round' => [
                        'type' => 'string',
                        'enum' => ['up', 'down'],
                    ],
                ],
            ],
            'type' => [
                'type' => 'string',
                'enum' => ['one_time', 'recurring'],
            ],
            'unit_amount' => [
                'type' => ['integer', 'null'],
            ],
            'unit_amount_decimal' => [
                'type' => ['string', 'null'],
            ],
            'tiers' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'up_to' => [
                            'oneOf' => [
                                ['type' => 'integer'],
                                [
                                    'type' => 'string',
                                    'enum' => ['inf'],
                                ],
                            ],
                        ],
                        'unit_amount' => [
                            'type' => ['integer', 'null'],
                        ],
                        'unit_amount_decimal' => [
                            'type' => ['string', 'null'],
                        ],
                        'flat_amount' => [
                            'type' => ['integer', 'null'],
                        ],
                    ],
                ],
                'description' => 'Only present with expand[]=tiers.',
            ],
        ],
        'required' => ['id', 'object', 'currency', 'type'],
    ],
    'PriceCreateParams' => [
        'type' => 'object',
        'properties' => [
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'product' => ['type' => 'string'],
            'product_data' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'active' => ['type' => 'boolean'],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                    'statement_descriptor' => ['type' => 'string'],
                    'unit_label' => ['type' => 'string'],
                ],
            ],
            'billing_scheme' => [
                'type' => 'string',
                'enum' => ['per_unit', 'tiered'],
            ],
            'unit_amount' => ['type' => 'integer', 'minimum' => 0],
            'unit_amount_decimal' => ['type' => 'string'],
            'tiers_mode' => [
                'type' => 'string',
                'enum' => ['graduated', 'volume'],
            ],
            'tiers' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'up_to' => [
                            'oneOf' => [
                                ['type' => 'integer'],
                                [
                                    'type' => 'string',
                                    'enum' => ['inf'],
                                ],
                            ],
                        ],
                        'unit_amount' => [
                            'type' => ['integer', 'null'],
                        ],
                        'unit_amount_decimal' => [
                            'type' => ['string', 'null'],
                        ],
                        'flat_amount' => [
                            'type' => ['integer', 'null'],
                        ],
                    ],
                ],
            ],
            'transform_quantity' => [
                'type' => 'object',
                'properties' => [
                    'divide_by' => ['type' => 'integer', 'minimum' => 1],
                    'round' => [
                        'type' => 'string',
                        'enum' => ['up', 'down'],
                    ],
                ],
                'required' => ['divide_by', 'round'],
            ],
            'recurring' => [
                'type' => 'object',
                'properties' => [
                    'interval' => [
                        'type' => 'string',
                        'enum' => ['day', 'week', 'month', 'year'],
                    ],
                    'interval_count' => ['type' => 'integer', 'minimum' => 1],
                    'usage_type' => [
                        'type' => 'string',
                        'enum' => ['licensed', 'metered'],
                    ],
                    'meter' => ['type' => 'string'],
                    'aggregate_usage' => [
                        'type' => 'string',
                        'enum' => ['sum', 'last_during_period', 'last_ever', 'max'],
                        'description' => 'Metered prices without a meter only (default sum).',
                    ],
                ],
                'required' => ['interval'],
            ],
            'lookup_key' => ['type' => 'string'],
            'transfer_lookup_key' => ['type' => 'boolean'],
            'nickname' => ['type' => 'string'],
            'tax_behavior' => [
                'type' => 'string',
                'enum' => ['inclusive', 'exclusive', 'unspecified'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'active' => ['type' => 'boolean'],
        ],
        'required' => ['currency'],
        'description' => 'Pass product or product_data. Prices are immutable apart from the update fields.',
    ],
    'PriceUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'active' => ['type' => 'boolean'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'nickname' => ['type' => 'string'],
            'lookup_key' => ['type' => 'string'],
            'transfer_lookup_key' => ['type' => 'boolean'],
            'tax_behavior' => [
                'type' => 'string',
                'enum' => ['inclusive', 'exclusive', 'unspecified'],
            ],
        ],
    ],
    'TaxRate' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'txr_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['tax_rate'],
            ],
            'active' => ['type' => 'boolean'],
            'country' => [
                'type' => ['string', 'null'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'display_name' => ['type' => 'string'],
            'inclusive' => ['type' => 'boolean'],
            'jurisdiction' => [
                'type' => ['string', 'null'],
            ],
            'livemode' => ['type' => 'boolean'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'percentage' => ['type' => 'number'],
            'state' => [
                'type' => ['string', 'null'],
            ],
            'tax_type' => [
                'type' => ['string', 'null'],
            ],
        ],
    ],
    'TaxSettings' => [
        'type' => 'object',
        'properties' => [
            'object' => ['type' => 'string', 'enum' => ['tax.settings']],
            'defaults' => [
                'type' => 'object',
                'properties' => [
                    'tax_behavior' => ['type' => ['string', 'null'], 'enum' => ['inclusive', 'exclusive', 'inferred_by_currency', null]],
                    'tax_code' => ['type' => 'null'],
                ],
            ],
            'head_office' => [
                'type' => ['object', 'null'],
                'properties' => ['address' => ['$ref' => '#/components/schemas/Address']],
            ],
            'livemode' => ['type' => 'boolean'],
            'status' => ['type' => 'string', 'enum' => ['active', 'pending']],
            'status_details' => [
                'type' => 'object',
                'description' => '`{"active": {}}`, or `{"pending": {"missing_fields": [...]}}` while the head office address is missing.',
            ],
        ],
    ],
    'TaxRegistration' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'taxreg_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['tax.registration']],
            'active_from' => ['type' => 'integer', 'format' => 'unix-time'],
            'country' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2 code.'],
            'country_options' => [
                'type' => 'object',
                'description' => 'Keyed by the lowercase country code: `{"us": {"state": "CA"}}`.',
            ],
            'created' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
            'expires_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
            'livemode' => ['type' => 'boolean'],
            'status' => ['type' => 'string', 'enum' => ['active', 'scheduled', 'expired']],
        ],
    ],
    'TaxRateCreateParams' => [
        'type' => 'object',
        'properties' => [
            'display_name' => ['type' => 'string'],
            'percentage' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
            'inclusive' => ['type' => 'boolean'],
            'country' => ['type' => 'string'],
            'state' => ['type' => 'string'],
            'tax_type' => ['type' => 'string', 'example' => 'vat'],
            'description' => ['type' => 'string'],
            'jurisdiction' => ['type' => 'string'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'active' => ['type' => 'boolean'],
        ],
        'required' => ['display_name', 'percentage', 'inclusive'],
    ],
    'TaxRateUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'active' => ['type' => 'boolean'],
            'description' => ['type' => 'string'],
            'display_name' => ['type' => 'string'],
            'jurisdiction' => ['type' => 'string'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'Coupon' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string'],
            'object' => [
                'type' => 'string',
                'enum' => ['coupon'],
            ],
            'amount_off' => [
                'type' => ['integer', 'null'],
            ],
            'percent_off' => [
                'type' => ['number', 'null'],
            ],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'duration' => [
                'type' => 'string',
                'enum' => ['once', 'repeating', 'forever'],
            ],
            'duration_in_months' => [
                'type' => ['integer', 'null'],
            ],
            'max_redemptions' => [
                'type' => ['integer', 'null'],
            ],
            'redeem_by' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'times_redeemed' => ['type' => 'integer'],
            'valid' => ['type' => 'boolean'],
            'name' => [
                'type' => ['string', 'null'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'livemode' => ['type' => 'boolean'],
            'applies_to' => [
                'type' => 'object',
                'properties' => [
                    'products' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                ],
                'description' => 'Only present with expand[]=applies_to.',
            ],
        ],
        'required' => ['id', 'object', 'duration'],
    ],
    'CouponCreateParams' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string'],
            'name' => ['type' => 'string', 'maxLength' => 40],
            'percent_off' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
            'amount_off' => ['type' => 'integer', 'minimum' => 1],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'duration' => [
                'type' => 'string',
                'enum' => ['once', 'repeating', 'forever'],
            ],
            'duration_in_months' => ['type' => 'integer', 'minimum' => 1],
            'max_redemptions' => ['type' => 'integer', 'minimum' => 1],
            'redeem_by' => ['type' => 'integer', 'format' => 'unix-time'],
            'applies_to' => [
                'type' => 'object',
                'properties' => [
                    'products' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Exactly one of percent_off or amount_off (with currency).',
    ],
    'CouponUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 40],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'PromotionCode' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'promo_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['promotion_code'],
            ],
            'active' => ['type' => 'boolean'],
            'code' => ['type' => 'string'],
            'promotion' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['coupon'],
                    ],
                    'coupon' => [
                        'oneOf' => [
                            ['type' => 'string'],
                            ['$ref' => '#/components/schemas/Coupon'],
                        ],
                        'description' => 'Id, or the full Coupon object when expanded.',
                    ],
                ],
            ],
            'coupon' => ['$ref' => '#/components/schemas/Coupon'],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'expires_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'max_redemptions' => [
                'type' => ['integer', 'null'],
            ],
            'restrictions' => [
                'type' => 'object',
                'properties' => [
                    'first_time_transaction' => ['type' => 'boolean'],
                    'minimum_amount' => [
                        'type' => ['integer', 'null'],
                    ],
                    'minimum_amount_currency' => [
                        'type' => ['string', 'null'],
                        'description' => 'Lowercase ISO 4217 code.',
                        'minLength' => 3,
                        'maxLength' => 3,
                        'example' => 'usd',
                    ],
                ],
            ],
            'times_redeemed' => ['type' => 'integer'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'livemode' => ['type' => 'boolean'],
        ],
        'required' => ['id', 'object', 'code', 'coupon'],
    ],
    'PromotionCodeCreateParams' => [
        'type' => 'object',
        'properties' => [
            'coupon' => ['type' => 'string'],
            'promotion' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['coupon'],
                    ],
                    'coupon' => ['type' => 'string'],
                ],
            ],
            'code' => [
                'type' => 'string',
                'pattern' => '^[A-Za-z0-9-]+$',
                'description' => 'Generated when omitted.',
            ],
            'active' => ['type' => 'boolean'],
            'customer' => ['type' => 'string'],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'max_redemptions' => ['type' => 'integer', 'minimum' => 1],
            'restrictions' => [
                'type' => 'object',
                'properties' => [
                    'first_time_transaction' => ['type' => 'boolean'],
                    'minimum_amount' => ['type' => 'integer'],
                    'minimum_amount_currency' => [
                        'type' => 'string',
                        'description' => 'Lowercase ISO 4217 code.',
                        'minLength' => 3,
                        'maxLength' => 3,
                        'example' => 'usd',
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Pass coupon or promotion[coupon].',
    ],
    'PromotionCodeUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'active' => ['type' => 'boolean'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'Discount' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'di_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['discount'],
            ],
            'source' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['coupon'],
                    ],
                    'coupon' => ['type' => 'string'],
                ],
            ],
            'coupon' => ['$ref' => '#/components/schemas/Coupon'],
            'promotion_code' => [
                'type' => ['string', 'null'],
            ],
            'customer' => [
                'type' => ['string', 'null'],
            ],
            'subscription' => [
                'type' => ['string', 'null'],
            ],
            'subscription_item' => [
                'type' => ['string', 'null'],
            ],
            'invoice' => [
                'type' => ['string', 'null'],
            ],
            'invoice_item' => [
                'type' => ['string', 'null'],
            ],
            'checkout_session' => [
                'type' => ['string', 'null'],
            ],
            'start' => ['type' => 'integer', 'format' => 'unix-time'],
            'end' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
        ],
    ],
    'InvoiceLineItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'il_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['line_item'],
            ],
            'livemode' => ['type' => 'boolean'],
            'invoice' => ['type' => 'string'],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'quantity' => [
                'type' => ['integer', 'null'],
            ],
            'unit_amount' => [
                'type' => ['integer', 'null'],
            ],
            'amount' => ['type' => 'integer'],
            'subtotal' => ['type' => 'integer'],
            'discountable' => ['type' => 'boolean'],
            'discounts' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'discount_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'discount' => ['type' => 'string'],
                    ],
                ],
            ],
            'taxes' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/TaxAmount'],
            ],
            'pretax_credit_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'credit_balance_transaction' => ['type' => ['string', 'null'], 'description' => 'Null on an invoice preview (nothing is consumed).'],
                        'type' => ['type' => 'string', 'enum' => ['credit_balance_transaction']],
                    ],
                ],
            ],
            'proration' => ['type' => 'boolean'],
            'price' => [
                'type' => ['string', 'null'],
            ],
            'subscription_item' => [
                'type' => ['string', 'null'],
            ],
            'parent' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['subscription_item_details', 'invoice_item_details'],
                    ],
                    'subscription_item_details' => ['type' => 'object'],
                    'invoice_item_details' => ['type' => 'object'],
                ],
            ],
            'pricing' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['price_details'],
                    ],
                    'price_details' => [
                        'type' => 'object',
                        'properties' => [
                            'price' => ['type' => 'string'],
                            'product' => [
                                'type' => ['string', 'null'],
                            ],
                        ],
                    ],
                    'unit_amount_decimal' => ['type' => 'string'],
                ],
            ],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'usage' => ['$ref' => '#/components/schemas/UsageOrigin'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['id', 'object', 'amount'],
    ],
    'InvoicePayment' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'inpay_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['invoice_payment'],
            ],
            'livemode' => ['type' => 'boolean'],
            'invoice' => ['type' => 'string'],
            'amount_paid' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['paid'],
            ],
            'payment' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['payment', 'out_of_band'],
                    ],
                    'reference' => [
                        'type' => ['string', 'null'],
                        'description' => 'Your payment_reference.',
                    ],
                    'payment' => [
                        'type' => ['string', 'null'],
                        'description' => 'pay_ id for provider payments.',
                    ],
                ],
            ],
            'status_transitions' => [
                'type' => 'object',
                'properties' => [
                    'paid_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                ],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'Invoice' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'in_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['invoice'],
            ],
            'livemode' => ['type' => 'boolean'],
            'number' => [
                'type' => ['string', 'null'],
            ],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'subscription' => [
                'type' => ['string', 'null'],
            ],
            'parent' => [
                'type' => ['object', 'null'],
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['draft', 'open', 'paid', 'void', 'uncollectible'],
            ],
            'billing_reason' => [
                'type' => 'string',
                'enum' => [
                    'subscription_create',
                    'subscription_cycle',
                    'subscription_update',
                    'subscription_threshold',
                    'manual',
                    'upcoming',
                ],
            ],
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'auto_advance' => ['type' => 'boolean'],
            'automatically_finalizes_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'attempted' => ['type' => 'boolean'],
            'attempt_count' => ['type' => 'integer'],
            'next_payment_attempt' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'due_date' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'effective_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'customer_email' => [
                'type' => ['string', 'null'],
            ],
            'customer_name' => [
                'type' => ['string', 'null'],
            ],
            'customer_phone' => [
                'type' => ['string', 'null'],
            ],
            'customer_address' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Address'],
                    ['type' => 'null'],
                ],
            ],
            'customer_tax_exempt' => [
                'type' => ['string', 'null'],
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'footer' => [
                'type' => ['string', 'null'],
            ],
            'statement_descriptor' => [
                'type' => ['string', 'null'],
            ],
            'custom_fields' => [
                'type' => ['array', 'null'],
                'items' => ['$ref' => '#/components/schemas/CustomField'],
            ],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'lines' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/InvoiceLineItem'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
            ],
            'period_start' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'period_end' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'subtotal' => ['type' => 'integer'],
            'subtotal_excluding_tax' => [
                'type' => ['integer', 'null'],
            ],
            'total_discount_amount' => [
                'type' => ['integer', 'null'],
            ],
            'total_discount_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'discount' => ['type' => 'string'],
                    ],
                ],
            ],
            'total_taxes' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/TaxAmount'],
            ],
            'total_pretax_credit_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'credit_balance_transaction' => ['type' => ['string', 'null'], 'description' => 'Null on an invoice preview (nothing is consumed).'],
                        'type' => ['type' => 'string', 'enum' => ['credit_balance_transaction']],
                    ],
                ],
                'description' => 'Credit grants applied at finalization, before tax; `total` is already net of them.',
            ],
            'total' => ['type' => 'integer'],
            'total_excluding_tax' => [
                'type' => ['integer', 'null'],
            ],
            'amount_due' => ['type' => 'integer'],
            'amount_paid' => ['type' => 'integer'],
            'amount_remaining' => ['type' => 'integer'],
            'amount_overpaid' => ['type' => 'integer'],
            'amount_paid_out_of_band' => ['type' => 'integer'],
            'starting_balance' => ['type' => 'integer'],
            'ending_balance' => [
                'type' => ['integer', 'null'],
            ],
            'pre_payment_credit_notes_amount' => ['type' => 'integer'],
            'post_payment_credit_notes_amount' => ['type' => 'integer'],
            'paid_out_of_band' => ['type' => 'boolean'],
            'last_payment_reference' => [
                'type' => ['string', 'null'],
            ],
            'last_payment_error' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'code' => [
                        'type' => ['string', 'null'],
                    ],
                    'message' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'payments' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/InvoicePayment'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
                'description' => 'Only present with expand[]=payments.',
            ],
            'status_transitions' => [
                'type' => 'object',
                'properties' => [
                    'finalized_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                    'paid_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                    'voided_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                    'marked_uncollectible_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                ],
            ],
            'hosted_invoice_url' => [
                'type' => ['string', 'null'],
            ],
            'invoice_pdf' => [
                'type' => ['string', 'null'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'payment_request' => [
                '$ref' => '#/components/schemas/PaymentRequest',
                'description' => 'Only on invoice.payment_requested events.',
            ],
            'calculation_version' => [
                'type' => ['integer', 'null'],
                'description' => 'Version of the invoice calculation rules the amounts were finalized with; null on drafts and on invoices finalized before versioning.',
            ],
        ],
        'required' => ['id', 'object', 'status', 'currency', 'amount_due', 'amount_remaining'],
    ],
    'PaymentRequest' => [
        'type' => 'object',
        'properties' => [
            'attempt' => ['type' => 'integer', 'description' => '1, 2, 3, ... per invoice.'],
            'phase' => [
                'type' => 'string',
                'enum' => ['grace', 'dunning', 'incomplete'],
            ],
            'requested_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'next_request_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'deadline_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'retryable' => [
                'type' => 'boolean',
                'description' => 'False after a hard decline was reported.',
            ],
            'last_payment_error' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'code' => [
                        'type' => ['string', 'null'],
                    ],
                    'message' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'amount_due' => ['type' => 'integer'],
            'amount_remaining' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'dedupe_key' => ['type' => 'string', 'example' => 'in_01hx...:2'],
        ],
        'description' => 'Extension carried by invoice.payment_requested events (data.object.payment_request).',
    ],
    'InvoiceCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'auto_advance' => ['type' => 'boolean'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'days_until_due' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650],
            'due_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'description' => ['type' => 'string', 'maxLength' => 1500],
            'footer' => ['type' => 'string', 'maxLength' => 5000],
            'statement_descriptor' => ['type' => 'string', 'maxLength' => 22],
            'custom_fields' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/CustomField'],
                'maxItems' => 4,
            ],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 10,
                'description' => 'Tax rate ids (txr_).',
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
            'effective_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'automatically_finalizes_at' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Within 5 years.',
            ],
            'number' => ['type' => 'string', 'maxLength' => 26],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'subscription' => ['type' => 'string'],
            'pending_invoice_items_behavior' => [
                'type' => 'string',
                'enum' => ['include', 'exclude'],
            ],
        ],
        'required' => ['customer'],
    ],
    'InvoiceUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'auto_advance' => ['type' => 'boolean'],
            'days_until_due' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650],
            'due_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'description' => ['type' => 'string', 'maxLength' => 1500],
            'footer' => ['type' => 'string', 'maxLength' => 5000],
            'statement_descriptor' => ['type' => 'string', 'maxLength' => 22],
            'custom_fields' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/CustomField'],
                'maxItems' => 4,
            ],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 10,
                'description' => 'Tax rate ids (txr_).',
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
            'effective_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'automatically_finalizes_at' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Within 5 years.',
            ],
            'number' => ['type' => 'string', 'maxLength' => 26],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Draft invoices only.',
    ],
    'InvoiceFinalizeParams' => [
        'type' => 'object',
        'properties' => [
            'auto_advance' => ['type' => 'boolean'],
        ],
    ],
    'InvoicePayParams' => [
        'type' => 'object',
        'properties' => [
            'payment_reference' => [
                'type' => 'string',
                'maxLength' => 255,
                'description' => 'Your charge id. Required unless paid_out_of_band=true. Reporting the same reference twice is a no-op.',
            ],
            'amount' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'Minor units; defaults to amount_remaining. A smaller amount is a partial payment.',
            ],
            'paid_at' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Between invoice finalization and now; defaults to now.',
            ],
            'paid_out_of_band' => ['type' => 'boolean'],
        ],
        'example' => ['payment_reference' => 'ch_9f2a', 'amount' => 2900],
    ],
    'InvoicePaymentFailedParams' => [
        'type' => 'object',
        'properties' => [
            'failure_code' => [
                'type' => 'string',
                'maxLength' => 100,
                'description' => 'Hard declines (lost_card, stolen_card, incorrect_number, pickup_card, revocation_of_authorization, ...) set payment_request.retryable=false.',
            ],
            'failure_message' => ['type' => 'string', 'maxLength' => 500],
        ],
    ],
    'InvoiceLineUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'amount' => ['type' => 'integer'],
            'discountable' => ['type' => 'boolean'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 10,
                'description' => 'Tax rate ids (txr_).',
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
        ],
    ],
    'InvoiceAddLinesParams' => [
        'type' => 'object',
        'properties' => [
            'lines' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'description' => ['type' => 'string', 'maxLength' => 5000],
                        'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                        'period' => ['$ref' => '#/components/schemas/Period'],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'amount' => ['type' => 'integer'],
                        'unit_amount' => ['type' => 'integer'],
                        'price' => ['type' => 'string'],
                        'discountable' => ['type' => 'boolean'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'maxItems' => 10,
                            'description' => 'Tax rate ids (txr_).',
                        ],
                        'discounts' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                            'maxItems' => 20,
                        ],
                        'invoice_item' => [
                            'type' => 'string',
                            'description' => 'Attach a pending invoice item instead.',
                        ],
                    ],
                ],
                'minItems' => 1,
            ],
        ],
        'required' => ['lines'],
    ],
    'InvoiceUpdateLinesParams' => [
        'type' => 'object',
        'properties' => [
            'lines' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'description' => ['type' => 'string', 'maxLength' => 5000],
                        'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                        'period' => ['$ref' => '#/components/schemas/Period'],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'amount' => ['type' => 'integer'],
                        'unit_amount' => ['type' => 'integer'],
                        'price' => ['type' => 'string'],
                        'discountable' => ['type' => 'boolean'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'maxItems' => 10,
                            'description' => 'Tax rate ids (txr_).',
                        ],
                        'discounts' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                            'maxItems' => 20,
                        ],
                    ],
                    'required' => ['id'],
                ],
                'minItems' => 1,
            ],
        ],
        'required' => ['lines'],
    ],
    'InvoiceRemoveLinesParams' => [
        'type' => 'object',
        'properties' => [
            'lines' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'behavior' => [
                            'type' => 'string',
                            'enum' => ['delete', 'unassign'],
                            'description' => 'unassign returns the item to pending.',
                        ],
                    ],
                    'required' => ['id'],
                ],
                'minItems' => 1,
            ],
        ],
        'required' => ['lines'],
    ],
    'InvoicePreviewParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'subscription' => ['type' => 'string'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'invoice_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'unit_amount' => ['type' => 'integer'],
                        'quantity' => ['type' => 'integer'],
                        'price' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                        'period' => ['$ref' => '#/components/schemas/Period'],
                    ],
                ],
                'maxItems' => 250,
            ],
            'subscription_details' => [
                'type' => 'object',
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'price' => ['type' => 'string'],
                                'quantity' => ['type' => 'integer', 'minimum' => 1],
                            ],
                            'required' => ['price'],
                        ],
                        'maxItems' => 20,
                    ],
                ],
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
        ],
        'description' => 'Pass customer or subscription. Nothing is stored and no event is emitted.',
    ],
    'InvoiceItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'ii_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['invoiceitem'],
            ],
            'livemode' => ['type' => 'boolean'],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'subscription' => [
                'type' => ['string', 'null'],
            ],
            'amount' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'date' => ['type' => 'integer', 'format' => 'unix-time'],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'discountable' => ['type' => 'boolean'],
            'discounts' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'price' => [
                'type' => ['string', 'null'],
            ],
            'quantity' => ['type' => 'integer'],
            'unit_amount' => [
                'type' => ['integer', 'null'],
            ],
            'proration' => ['type' => 'boolean'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'usage' => ['$ref' => '#/components/schemas/UsageOrigin'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['id', 'object', 'amount', 'currency'],
    ],
    'InvoiceItemCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'price' => ['type' => 'string'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'invoice' => [
                'type' => 'string',
                'description' => 'Add to this draft invoice instead of leaving the item pending.',
            ],
            'subscription' => ['type' => 'string'],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
            'amount' => ['type' => 'integer'],
            'unit_amount' => ['type' => 'integer'],
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'discountable' => ['type' => 'boolean'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 10,
                'description' => 'Tax rate ids (txr_).',
            ],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['customer'],
        'description' => 'Pass amount, price, or unit_amount + quantity.',
    ],
    'InvoiceItemUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'amount' => ['type' => 'integer'],
            'unit_amount' => ['type' => 'integer'],
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'discountable' => ['type' => 'boolean'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 10,
                'description' => 'Tax rate ids (txr_).',
            ],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Proration items cannot be edited.',
    ],
    'CreditNoteLineItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'cnli_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['credit_note_line_item'],
            ],
            'livemode' => ['type' => 'boolean'],
            'type' => [
                'type' => 'string',
                'enum' => ['invoice_line_item', 'custom_line_item'],
            ],
            'invoice_line_item' => [
                'type' => ['string', 'null'],
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'quantity' => [
                'type' => ['integer', 'null'],
            ],
            'unit_amount' => [
                'type' => ['integer', 'null'],
            ],
            'amount' => ['type' => 'integer'],
            'discount_amount' => ['type' => 'integer'],
            'pretax_credit_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'credit_balance_transaction' => ['type' => ['string', 'null'], 'description' => 'Null on an invoice preview (nothing is consumed).'],
                        'type' => ['type' => 'string', 'enum' => ['credit_balance_transaction']],
                    ],
                ],
            ],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'taxes' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/TaxAmount'],
            ],
        ],
    ],
    'CreditNote' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'cn_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['credit_note'],
            ],
            'livemode' => ['type' => 'boolean'],
            'number' => [
                'type' => ['string', 'null'],
            ],
            'invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'customer_balance_transaction' => [
                'type' => ['string', 'null'],
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['issued', 'void'],
            ],
            'type' => [
                'type' => 'string',
                'enum' => ['pre_payment', 'post_payment'],
            ],
            'reason' => [
                'type' => ['string', 'null'],
                'enum' => [
                    'duplicate',
                    'fraudulent',
                    'order_change',
                    'product_unsatisfactory',
                    null,
                ],
            ],
            'memo' => [
                'type' => ['string', 'null'],
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'subtotal' => ['type' => 'integer'],
            'discount_amount' => ['type' => 'integer'],
            'discount_amounts' => [
                'type' => 'array',
                'items' => ['type' => 'object'],
            ],
            'pretax_credit_amounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'credit_balance_transaction' => ['type' => ['string', 'null'], 'description' => 'Null on an invoice preview (nothing is consumed).'],
                        'type' => ['type' => 'string', 'enum' => ['credit_balance_transaction']],
                    ],
                ],
                'description' => 'Credit grant amounts the credited lines carry; they are given back to the grants. `total` is net of them.',
            ],
            'total_taxes' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/TaxAmount'],
            ],
            'total' => ['type' => 'integer'],
            'amount' => ['type' => 'integer'],
            'pre_payment_amount' => ['type' => 'integer'],
            'post_payment_amount' => ['type' => 'integer'],
            'credit_amount' => ['type' => 'integer'],
            'out_of_band_amount' => ['type' => 'integer'],
            'refunds' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'example' => 'cnrf_01hx...'],
                        'amount' => ['type' => 'integer'],
                        'status' => ['type' => 'string', 'enum' => ['recorded', 'reversed'], 'description' => 'reversed: the refund failed or was canceled after it succeeded; its amount moved to credit_amount (customer balance).'],
                        'reference' => ['type' => ['string', 'null'], 'description' => 'The re_ id or the reference of the refund (refunds[].refund or refund_reference); refund_reference may also name a refund made outside billing.'],
                    ],
                ],
                'description' => 'Refund references you recorded (no money moves).',
            ],
            'lines' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/CreditNoteLineItem'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
            ],
            'effective_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'voided_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'pdf' => [
                'type' => ['string', 'null'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
        ],
        'required' => ['id', 'object', 'invoice', 'status', 'total'],
    ],
    'CreditNoteCreateParams' => [
        'type' => 'object',
        'properties' => [
            'invoice' => ['type' => 'string'],
            'amount' => ['type' => 'integer', 'minimum' => 1],
            'lines' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => [
                            'type' => 'string',
                            'enum' => ['invoice_line_item', 'custom_line_item'],
                        ],
                        'invoice_line_item' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                        'amount' => ['type' => 'integer'],
                        'description' => ['type' => 'string'],
                        'unit_amount' => ['type' => 'integer', 'minimum' => 0],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                    ],
                ],
                'maxItems' => 250,
            ],
            'reason' => [
                'type' => 'string',
                'enum' => ['duplicate', 'fraudulent', 'order_change', 'product_unsatisfactory'],
            ],
            'memo' => ['type' => 'string', 'maxLength' => 5000],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'effective_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'credit_amount' => [
                'type' => 'integer',
                'minimum' => 0,
                'description' => 'Credited to the customer balance.',
            ],
            'refund_amount' => [
                'type' => 'integer',
                'minimum' => 0,
                'description' => 'A refund you issued yourself; pair with refund_reference.',
            ],
            'refund_reference' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Free text for a refund made outside billing; when it is the re_ id or reference of a recorded refund it is checked like refunds[].'],
            'refunds' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'amount_refunded' => ['type' => 'integer', 'minimum' => 1],
                        'refund' => ['type' => 'string', 'maxLength' => 255],
                    ],
                    'required' => ['amount_refunded', 'refund'],
                ],
                'maxItems' => 10,
                'description' => 'Recorded refunds (re_ id or reference) of a succeeded payment of this invoice whose money reached it, pending or succeeded, in the invoice currency. The issued credit notes of the invoice never claim more of one refund than its amount: 400 resource_missing, credit_note_refund_not_on_invoice, credit_note_refund_not_creditable or credit_note_refund_exceeds_refund.',
            ],
            'out_of_band_amount' => ['type' => 'integer', 'minimum' => 0],
            'email_type' => [
                'type' => 'string',
                'enum' => ['credit_note', 'none'],
            ],
        ],
        'required' => ['invoice'],
        'description' => 'Pass amount or lines. Also accepted as a query string by the preview endpoints.',
    ],
    'CreditNoteUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'memo' => ['type' => 'string', 'maxLength' => 5000],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'SubscriptionItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'si_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['subscription_item'],
            ],
            'subscription' => ['type' => 'string'],
            'price' => ['$ref' => '#/components/schemas/Price'],
            'plan' => [
                'type' => ['object', 'null'],
                'description' => 'Legacy plan view of a recurring price.',
            ],
            'quantity' => [
                'type' => ['integer', 'null'],
            ],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'current_period_start' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'current_period_end' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'subscription', 'price'],
    ],
    'Subscription' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'sub_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['subscription'],
            ],
            'livemode' => ['type' => 'boolean'],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => [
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
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'days_until_due' => [
                'type' => ['integer', 'null'],
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'default_payment_method' => [
                'type' => ['string', 'null'],
            ],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'items' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/SubscriptionItem'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
            ],
            'start_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'billing_cycle_anchor' => ['type' => 'integer', 'format' => 'unix-time'],
            'billing_cycle_anchor_config' => [
                'type' => ['object', 'null'],
            ],
            'current_period_start' => ['type' => 'integer', 'format' => 'unix-time'],
            'current_period_end' => ['type' => 'integer', 'format' => 'unix-time'],
            'trial_start' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'trial_end' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'trial_settings' => [
                'type' => 'object',
                'properties' => [
                    'end_behavior' => [
                        'type' => 'object',
                        'properties' => [
                            'missing_payment_method' => [
                                'type' => 'string',
                                'enum' => ['create_invoice', 'cancel', 'pause'],
                            ],
                            'billing_cycle_anchor' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'cancel_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'cancel_at_period_end' => ['type' => 'boolean'],
            'canceled_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'ended_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'cancellation_details' => [
                'type' => 'object',
                'properties' => [
                    'reason' => [
                        'type' => ['string', 'null'],
                    ],
                    'comment' => [
                        'type' => ['string', 'null'],
                    ],
                    'feedback' => [
                        'type' => ['string', 'null'],
                        'enum' => [
                            'customer_service',
                            'low_quality',
                            'missing_features',
                            'other',
                            'switched_service',
                            'too_complex',
                            'too_expensive',
                            'unused',
                            null,
                        ],
                    ],
                ],
            ],
            'pause_collection' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'behavior' => [
                        'type' => 'string',
                        'enum' => ['keep_as_draft', 'mark_uncollectible', 'void'],
                    ],
                    'resumes_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                ],
            ],
            'billing_thresholds' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'amount_gte' => ['type' => 'integer'],
                    'reset_billing_cycle_anchor' => ['type' => 'boolean'],
                ],
            ],
            'paused_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
                'description' => 'When the subscription was paused (status paused); null otherwise.',
            ],
            'pause_resumes_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
                'description' => 'Scheduled automatic resume of a paused subscription.',
            ],
            'discount' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Discount'],
                    ['type' => 'null'],
                ],
            ],
            'discounts' => [
                'type' => 'array',
                'items' => [
                    'oneOf' => [
                        ['type' => 'string'],
                        ['$ref' => '#/components/schemas/Discount'],
                    ],
                ],
                'description' => 'Discount ids, or Discount objects with expand[]=discounts.',
            ],
            'latest_invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'schedule' => [
                'type' => ['string', 'null'],
            ],
            'dunning_policy' => ['type' => ['string', 'null'], 'description' => 'Not in Stripe. The dunning policy of this subscription; null uses the customer\'s, then the account settings.'],
            'access_suspended_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time', 'description' => 'Not in Stripe. Set when a past_due subscription reached its access cutoff: entitlements end while payment requests go on. Cleared when it is back in good standing.'],
            'test_clock' => [
                'type' => ['string', 'null'],
            ],
            'billing_mode' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string'],
                ],
            ],
            'automatic_tax' => [
                'type' => 'object',
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => [
            'id',
            'object',
            'customer',
            'status',
            'items',
            'current_period_start',
            'current_period_end',
        ],
    ],
    'SubscriptionCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'maxItems' => 5,
                            'description' => 'Tax rate ids (txr_).',
                        ],
                        'discounts' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                            'maxItems' => 20,
                        ],
                    ],
                    'required' => ['price'],
                ],
                'minItems' => 1,
                'maxItems' => 20,
            ],
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'days_until_due' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 3650,
                'description' => 'Required for send_invoice.',
            ],
            'payment_behavior' => [
                'type' => 'string',
                'enum' => ['default_incomplete', 'allow_incomplete'],
                'description' => 'default_incomplete keeps the subscription incomplete until the first invoice is reported paid.',
            ],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'cancel_at' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['min_period_end', 'max_period_end', 'max_billed_until'],
                    ],
                ],
            ],
            'cancel_at_period_end' => ['type' => 'boolean'],
            'trial_end' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['now'],
                    ],
                ],
            ],
            'trial_settings' => [
                'type' => 'object',
                'properties' => [
                    'end_behavior' => [
                        'type' => 'object',
                        'properties' => [
                            'missing_payment_method' => [
                                'type' => 'string',
                                'enum' => ['create_invoice', 'cancel', 'pause'],
                            ],
                            'billing_cycle_anchor' => [
                                'type' => 'string',
                                'enum' => ['now', 'unchanged'],
                            ],
                        ],
                    ],
                ],
            ],
            'default_payment_method' => ['type' => 'string', 'maxLength' => 255],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 5,
                'description' => 'Tax rate ids (txr_).',
            ],
            'description' => ['type' => 'string', 'maxLength' => 500],
            'dunning_policy' => ['type' => 'string', 'description' => 'Not in Stripe. A dunning policy id for this subscription; empty to fall back to the customer policy, then the account settings.'],
            'coupon' => ['type' => 'string'],
            'promotion_code' => ['type' => 'string'],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
            'pause_collection' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'behavior' => [
                        'type' => 'string',
                        'enum' => ['keep_as_draft', 'mark_uncollectible', 'void'],
                    ],
                    'resumes_at' => ['type' => 'integer', 'format' => 'unix-time'],
                ],
            ],
            'billing_thresholds' => [
                'type' => ['object', 'null'],
                'description' => 'Invoice metered usage mid-period once it reaches `amount_gte`; empty clears it.',
                'properties' => [
                    'amount_gte' => ['type' => 'integer'],
                    'reset_billing_cycle_anchor' => ['type' => 'boolean'],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'billing_cycle_anchor' => ['type' => 'integer', 'format' => 'unix-time'],
            'billing_cycle_anchor_config' => [
                'type' => 'object',
                'properties' => [
                    'day_of_month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 31],
                    'month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    'hour' => ['type' => 'integer'],
                    'minute' => ['type' => 'integer'],
                    'second' => ['type' => 'integer'],
                ],
                'required' => ['day_of_month'],
            ],
            'backdate_start_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'trial_period_days' => ['type' => 'integer', 'minimum' => 0],
            'add_invoice_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['price'],
                ],
                'maxItems' => 20,
            ],
        ],
        'required' => ['customer', 'items'],
        'example' => [
            'customer' => 'cus_01hx...',
            'items' => [
                ['price' => 'price_01hx...', 'quantity' => 1],
            ],
            'payment_behavior' => 'default_incomplete',
        ],
    ],
    'SubscriptionUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => [
                            'type' => 'string',
                            'description' => 'Existing item id; omit to add an item.',
                        ],
                        'deleted' => ['type' => 'boolean'],
                        'clear_usage' => ['type' => 'boolean'],
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'maxItems' => 5,
                            'description' => 'Tax rate ids (txr_).',
                        ],
                        'discounts' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'coupon' => ['type' => 'string'],
                                    'promotion_code' => ['type' => 'string'],
                                    'discount' => ['type' => 'string', 'description' => 'A discount (di_) of this item to keep.'],
                                ],
                            ],
                            'maxItems' => 20,
                        ],
                    ],
                ],
                'maxItems' => 20,
            ],
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'days_until_due' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 3650,
                'description' => 'Required for send_invoice.',
            ],
            'payment_behavior' => [
                'type' => 'string',
                'enum' => ['default_incomplete', 'allow_incomplete'],
                'description' => 'default_incomplete keeps the subscription incomplete until the first invoice is reported paid.',
            ],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'cancel_at' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['min_period_end', 'max_period_end', 'max_billed_until'],
                    ],
                ],
            ],
            'cancel_at_period_end' => ['type' => 'boolean'],
            'trial_end' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['now'],
                    ],
                ],
            ],
            'trial_settings' => [
                'type' => 'object',
                'properties' => [
                    'end_behavior' => [
                        'type' => 'object',
                        'properties' => [
                            'missing_payment_method' => [
                                'type' => 'string',
                                'enum' => ['create_invoice', 'cancel', 'pause'],
                            ],
                            'billing_cycle_anchor' => [
                                'type' => 'string',
                                'enum' => ['now', 'unchanged'],
                            ],
                        ],
                    ],
                ],
            ],
            'default_payment_method' => ['type' => 'string', 'maxLength' => 255],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 5,
                'description' => 'Tax rate ids (txr_).',
            ],
            'description' => ['type' => 'string', 'maxLength' => 500],
            'dunning_policy' => ['type' => 'string', 'description' => 'Not in Stripe. A dunning policy id for this subscription; empty to fall back to the customer policy, then the account settings.'],
            'coupon' => ['type' => 'string'],
            'promotion_code' => ['type' => 'string'],
            'discounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'coupon' => ['type' => 'string'],
                        'promotion_code' => ['type' => 'string'],
                        'discount' => ['type' => 'string', 'description' => 'An existing discount (di_) to keep.'],
                    ],
                ],
                'maxItems' => 20,
            ],
            'add_invoice_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['price'],
                ],
                'maxItems' => 20,
            ],
            'pause_collection' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'behavior' => [
                        'type' => 'string',
                        'enum' => ['keep_as_draft', 'mark_uncollectible', 'void'],
                    ],
                    'resumes_at' => ['type' => 'integer', 'format' => 'unix-time'],
                ],
            ],
            'billing_thresholds' => [
                'type' => ['object', 'null'],
                'description' => 'Invoice metered usage mid-period once it reaches `amount_gte`; empty clears it.',
                'properties' => [
                    'amount_gte' => ['type' => 'integer'],
                    'reset_billing_cycle_anchor' => ['type' => 'boolean'],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'billing_cycle_anchor' => [
                'type' => 'string',
                'enum' => ['now', 'unchanged'],
            ],
            'proration_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'cancellation_details' => [
                'type' => 'object',
                'properties' => [
                    'comment' => ['type' => 'string', 'maxLength' => 5000],
                    'feedback' => [
                        'type' => 'string',
                        'enum' => [
                            'customer_service',
                            'low_quality',
                            'missing_features',
                            'other',
                            'switched_service',
                            'too_complex',
                            'too_expensive',
                            'unused',
                        ],
                    ],
                ],
            ],
        ],
        'description' => 'Subscriptions managed by a schedule only accept metadata and description.',
    ],
    'SubscriptionCancelParams' => [
        'type' => 'object',
        'properties' => [
            'invoice_now' => ['type' => 'boolean'],
            'prorate' => ['type' => 'boolean'],
            'cancellation_details' => [
                'type' => 'object',
                'properties' => [
                    'comment' => ['type' => 'string', 'maxLength' => 5000],
                    'feedback' => [
                        'type' => 'string',
                        'enum' => [
                            'customer_service',
                            'low_quality',
                            'missing_features',
                            'other',
                            'switched_service',
                            'too_complex',
                            'too_expensive',
                            'unused',
                        ],
                    ],
                ],
            ],
        ],
    ],
    'SubscriptionPauseParams' => [
        'type' => 'object',
        'properties' => [
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none'],
                'description' => '`create_prorations` (default) credits the unused rest of the paid period as a pending proration for the first invoice after resume; `none` skips the credit.',
            ],
            'resumes_at' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Resume automatically at this future moment (as `billing_cycle_anchor=now`).',
            ],
        ],
    ],
    'SubscriptionResumeParams' => [
        'type' => 'object',
        'properties' => [
            'billing_cycle_anchor' => [
                'type' => 'string',
                'enum' => ['now', 'unchanged'],
                'description' => '`now` (default): a new period starts at the resume moment and is invoiced at once. `unchanged`: the anchor is kept and the stub up to the next boundary is prorated.',
            ],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
        ],
    ],
    'SubscriptionItemCreateParams' => [
        'type' => 'object',
        'properties' => [
            'subscription' => ['type' => 'string'],
            'price' => ['type' => 'string'],
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 5,
                'description' => 'Tax rate ids (txr_).',
            ],
            'payment_behavior' => [
                'type' => 'string',
                'enum' => ['default_incomplete', 'allow_incomplete'],
            ],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'proration_date' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['subscription', 'price'],
    ],
    'SubscriptionItemUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'price' => ['type' => 'string'],
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 5,
                'description' => 'Tax rate ids (txr_).',
            ],
            'clear_usage' => ['type' => 'boolean'],
            'payment_behavior' => [
                'type' => 'string',
                'enum' => ['default_incomplete', 'allow_incomplete'],
            ],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'proration_date' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'SubscriptionItemDeleteParams' => [
        'type' => 'object',
        'properties' => [
            'clear_usage' => ['type' => 'boolean'],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'proration_date' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'UsageRecord' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'mbur_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['usage_record'],
            ],
            'livemode' => ['type' => 'boolean'],
            'subscription_item' => ['type' => 'string'],
            'quantity' => ['type' => 'integer'],
            'action' => [
                'type' => 'string',
                'enum' => ['increment', 'set'],
            ],
            'timestamp' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'UsageRecordCreateParams' => [
        'type' => 'object',
        'properties' => [
            'quantity' => ['type' => 'integer', 'minimum' => 0],
            'timestamp' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['now'],
                    ],
                ],
            ],
            'action' => [
                'type' => 'string',
                'enum' => ['increment', 'set'],
            ],
        ],
        'required' => ['quantity'],
    ],
    'UsageRecordSummary' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'sis_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['usage_record_summary'],
            ],
            'invoice' => [
                'type' => ['string', 'null'],
            ],
            'livemode' => ['type' => 'boolean'],
            'period' => ['$ref' => '#/components/schemas/Period'],
            'subscription_item' => ['type' => 'string'],
            'total_usage' => ['type' => 'integer'],
        ],
    ],
    'SubscriptionSchedulePhase' => [
        'type' => 'object',
        'properties' => [
            'start_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'end_date' => ['type' => 'integer', 'format' => 'unix-time'],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'The schedule currency: phases[0][currency], else the customer currency, else the first price currency. Every phase uses it; prices bill through currency_options.',
            ],
            'iterations' => ['type' => 'integer', 'minimum' => 1],
            'duration' => [
                'type' => 'object',
                'properties' => [
                    'interval' => [
                        'type' => 'string',
                        'enum' => ['day', 'week', 'month', 'year'],
                    ],
                    'interval_count' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['interval'],
            ],
            'items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                        'tax_rates' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'maxItems' => 5,
                            'description' => 'Tax rate ids (txr_).',
                        ],
                        'discounts' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                            'maxItems' => 20,
                        ],
                    ],
                    'required' => ['price'],
                ],
                'minItems' => 1,
                'maxItems' => 20,
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 20,
            ],
            'add_invoice_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['price'],
                ],
                'maxItems' => 20,
            ],
            'billing_cycle_anchor' => [
                'type' => 'string',
                'enum' => ['automatic', 'phase_start'],
            ],
            'collection_method' => [
                'type' => 'string',
                'enum' => ['charge_automatically', 'send_invoice'],
            ],
            'default_payment_method' => ['type' => 'string'],
            'default_tax_rates' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'maxItems' => 5,
                'description' => 'Tax rate ids (txr_).',
            ],
            'description' => ['type' => 'string', 'maxLength' => 500],
            'invoice_settings' => [
                'type' => 'object',
                'properties' => [
                    'days_until_due' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
            'trial_end' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['items'],
    ],
    'SubscriptionSchedule' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'sub_sched_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['subscription_schedule'],
            ],
            'livemode' => ['type' => 'boolean'],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'subscription' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Subscription'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Subscription object when expanded.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['not_started', 'active', 'completed', 'released', 'canceled'],
            ],
            'end_behavior' => [
                'type' => 'string',
                'enum' => ['release', 'cancel'],
            ],
            'current_phase' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'start_date' => ['type' => 'integer', 'format' => 'unix-time'],
                    'end_date' => ['type' => 'integer', 'format' => 'unix-time'],
                ],
            ],
            'phases' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/SubscriptionSchedulePhase'],
            ],
            'default_settings' => [
                'type' => 'object',
                'properties' => [
                    'billing_cycle_anchor' => [
                        'type' => 'string',
                        'enum' => ['automatic', 'phase_start'],
                    ],
                    'collection_method' => [
                        'type' => 'string',
                        'enum' => ['charge_automatically', 'send_invoice'],
                    ],
                    'default_payment_method' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'invoice_settings' => [
                        'type' => 'object',
                        'properties' => [
                            'days_until_due' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
            'released_subscription' => [
                'type' => ['string', 'null'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'canceled_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'completed_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'released_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'test_clock' => [
                'type' => ['string', 'null'],
            ],
        ],
    ],
    'SubscriptionScheduleCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'from_subscription' => [
                'type' => 'string',
                'description' => 'Build the schedule from an existing subscription (no other parameters).',
            ],
            'start_date' => [
                'oneOf' => [
                    ['type' => 'integer', 'format' => 'unix-time'],
                    [
                        'type' => 'string',
                        'enum' => ['now'],
                    ],
                ],
            ],
            'end_behavior' => [
                'type' => 'string',
                'enum' => ['release', 'cancel'],
            ],
            'phases' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/SubscriptionSchedulePhase'],
                'minItems' => 1,
                'maxItems' => 10,
            ],
            'default_settings' => [
                'type' => 'object',
                'properties' => [
                    'billing_cycle_anchor' => [
                        'type' => 'string',
                        'enum' => ['automatic', 'phase_start'],
                    ],
                    'collection_method' => [
                        'type' => 'string',
                        'enum' => ['charge_automatically', 'send_invoice'],
                    ],
                    'default_payment_method' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'invoice_settings' => [
                        'type' => 'object',
                        'properties' => [
                            'days_until_due' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Pass customer + phases, or from_subscription.',
    ],
    'SubscriptionScheduleUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'phases' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/SubscriptionSchedulePhase'],
                'minItems' => 1,
                'maxItems' => 10,
            ],
            'end_behavior' => [
                'type' => 'string',
                'enum' => ['release', 'cancel'],
            ],
            'default_settings' => [
                'type' => 'object',
                'properties' => [
                    'billing_cycle_anchor' => [
                        'type' => 'string',
                        'enum' => ['automatic', 'phase_start'],
                    ],
                    'collection_method' => [
                        'type' => 'string',
                        'enum' => ['charge_automatically', 'send_invoice'],
                    ],
                    'default_payment_method' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'invoice_settings' => [
                        'type' => 'object',
                        'properties' => [
                            'days_until_due' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'proration_behavior' => [
                'type' => 'string',
                'enum' => ['create_prorations', 'none', 'always_invoice'],
            ],
        ],
    ],
    'SubscriptionScheduleReleaseParams' => [
        'type' => 'object',
        'properties' => [
            'preserve_cancel_date' => ['type' => 'boolean'],
        ],
    ],
    'SubscriptionScheduleCancelParams' => [
        'type' => 'object',
        'properties' => [
            'invoice_now' => ['type' => 'boolean', 'default' => true],
            'prorate' => ['type' => 'boolean', 'default' => true],
        ],
    ],
    'BillingMeter' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'mtr_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['billing.meter'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'updated' => ['type' => 'integer', 'format' => 'unix-time'],
            'display_name' => ['type' => 'string'],
            'event_name' => ['type' => 'string'],
            'default_aggregation' => [
                'type' => 'object',
                'properties' => [
                    'formula' => [
                        'type' => 'string',
                        'enum' => ['sum', 'count', 'last'],
                    ],
                ],
            ],
            'customer_mapping' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['by_id'],
                    ],
                    'event_payload_key' => ['type' => 'string'],
                ],
            ],
            'value_settings' => [
                'type' => 'object',
                'properties' => [
                    'event_payload_key' => ['type' => 'string'],
                ],
            ],
            'event_time_window' => [
                'type' => ['string', 'null'],
                'enum' => ['day', 'hour', null],
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['active', 'inactive'],
            ],
            'status_transitions' => [
                'type' => 'object',
                'properties' => [
                    'deactivated_at' => [
                        'type' => ['integer', 'null'],
                        'format' => 'unix-time',
                    ],
                ],
            ],
            'livemode' => ['type' => 'boolean'],
        ],
    ],
    'BillingMeterCreateParams' => [
        'type' => 'object',
        'properties' => [
            'display_name' => ['type' => 'string'],
            'event_name' => ['type' => 'string'],
            'default_aggregation' => [
                'type' => 'object',
                'properties' => [
                    'formula' => [
                        'type' => 'string',
                        'enum' => ['sum', 'count', 'last'],
                    ],
                ],
                'required' => ['formula'],
            ],
            'customer_mapping' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['by_id'],
                    ],
                    'event_payload_key' => ['type' => 'string'],
                ],
            ],
            'value_settings' => [
                'type' => 'object',
                'properties' => [
                    'event_payload_key' => ['type' => 'string'],
                ],
            ],
            'event_time_window' => [
                'type' => 'string',
                'enum' => ['day', 'hour'],
            ],
        ],
        'required' => ['display_name', 'event_name', 'default_aggregation'],
    ],
    'BillingMeterUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'display_name' => ['type' => 'string'],
        ],
    ],
    'MeterEvent' => [
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['billing.meter_event'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'event_name' => ['type' => 'string'],
            'identifier' => ['type' => 'string'],
            'livemode' => ['type' => 'boolean'],
            'payload' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
            ],
            'timestamp' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'MeterEventCreateParams' => [
        'type' => 'object',
        'properties' => [
            'event_name' => ['type' => 'string', 'maxLength' => 100],
            'payload' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
                'description' => 'String values; carries the customer id under the meter\'s customer_mapping key and the value under value_settings.',
                'example' => ['stripe_customer_id' => 'cus_01hx...', 'value' => '25'],
            ],
            'identifier' => [
                'type' => 'string',
                'maxLength' => 100,
                'description' => 'Per-event idempotency key.',
            ],
            'timestamp' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Defaults to now.',
            ],
        ],
        'required' => ['event_name', 'payload'],
    ],
    'MeterEventAdjustment' => [
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['billing.meter_event_adjustment'],
            ],
            'livemode' => ['type' => 'boolean'],
            'status' => [
                'type' => 'string',
                'enum' => ['complete'],
            ],
            'event_name' => ['type' => 'string'],
            'type' => [
                'type' => 'string',
                'enum' => ['cancel'],
            ],
            'cancel' => [
                'type' => 'object',
                'properties' => [
                    'identifier' => ['type' => 'string'],
                ],
            ],
        ],
    ],
    'MeterEventAdjustmentCreateParams' => [
        'type' => 'object',
        'properties' => [
            'event_name' => ['type' => 'string', 'maxLength' => 100],
            'type' => [
                'type' => 'string',
                'enum' => ['cancel'],
            ],
            'cancel' => [
                'type' => 'object',
                'properties' => [
                    'identifier' => ['type' => 'string', 'maxLength' => 100],
                ],
                'required' => ['identifier'],
            ],
        ],
        'required' => ['event_name', 'type', 'cancel'],
    ],
    'MeterEventSummary' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string'],
            'object' => [
                'type' => 'string',
                'enum' => ['billing.meter_event_summary'],
            ],
            'aggregated_value' => ['type' => 'number'],
            'start_time' => ['type' => 'integer', 'format' => 'unix-time'],
            'end_time' => ['type' => 'integer', 'format' => 'unix-time'],
            'livemode' => ['type' => 'boolean'],
            'meter' => ['type' => 'string'],
        ],
    ],
    'Payment' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'pay_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['payment'],
            ],
            'livemode' => ['type' => 'boolean'],
            'invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'payment_method' => [
                'type' => ['string', 'null'],
                'description' => 'The payment method an off-session charge used (pm_...).',
            ],
            'provider' => ['type' => 'string', 'example' => 'zarinpal', 'description' => 'The driver key: a connected gateway driver, or the platform provider (external, fake).'],
            'payment_gateway' => [
                'type' => ['string', 'null'],
                'description' => 'The payment gateway connection that collects it (pgw_...); null for the platform provider.',
            ],
            'provider_reference' => [
                'type' => ['string', 'null'],
            ],
            'provider_details' => [
                'type' => 'object',
                'additionalProperties' => ['type' => ['string', 'integer', 'null']],
                'description' => 'Gateway values kept for reconciliation: SEP ref_num, trace_no and rrn, Mellat sale_reference_id, Parsian rrn and trace_no, Pasargad reference_number and track_id, the bank order_id of Mellat, Parsian and Pasargad, the Zarinpal ref_id; reported_amount and reported_currency when a gateway reported another amount (failure_code amount_mismatch, payment.requires_refund); over_collected_amount when the merchant reported this payment under its provider_reference for less than the gateway collected (payment.requires_refund until refunds reach it).',
            ],
            'amount' => ['type' => 'integer'],
            'amount_received' => ['type' => 'integer'],
            'refunded_amount' => ['type' => 'integer', 'description' => 'Succeeded refunds, in the currency the gateway collected (provider_details.reported_currency for an amount_mismatch payment).'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'],
            ],
            'redirect_url' => [
                'type' => ['string', 'null'],
                'description' => 'Send the customer here to pay (customer-present flow). For gateways that need a POST form this is a hosted page that submits it.',
            ],
            'failure_code' => [
                'type' => ['string', 'null'],
                'description' => 'Why it failed or was canceled: the gateway decline code, amount_mismatch (the money was refused; payment.requires_refund when it was not refunded automatically), abandoned (canceled by billing:payments:reconcile after the cut-off).',
            ],
            'failure_message' => [
                'type' => ['string', 'null'],
            ],
            'requires_refund_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
                'description' => 'Set when payment.requires_refund was sent (money collected that billing does not keep), null again once that money (or provider_details.over_collected_amount) is refunded; set again if such a refund fails at the gateway.',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'amount', 'currency', 'status'],
    ],
    'PaymentCreateParams' => [
        'type' => 'object',
        'properties' => [
            'invoice' => ['type' => 'string'],
            'provider' => [
                'type' => 'string',
                'description' => 'An explicit platform provider (external, fake). Usually omitted.',
            ],
            'payment_gateway' => [
                'type' => 'string',
                'description' => 'The connection to collect with (pgw_...). Defaults to the default or only active connection able to collect the invoice, else the platform provider; with none: 400 payment_gateway_unavailable.',
            ],
            'return_url' => [
                'type' => 'string',
                'maxLength' => 2048,
                'description' => 'https only in live mode.',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['invoice'],
    ],
    'PaymentGateway' => [
        'type' => 'object',
        'description' => 'A connection of this account to a payment gateway driver. Credentials are write-only.',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'pgw_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['payment_gateway']],
            'livemode' => ['type' => 'boolean', 'description' => 'Test-mode connections use the gateway sandbox and only settle test payments.'],
            'driver' => ['type' => 'string', 'example' => 'zarinpal'],
            'name' => ['type' => 'string'],
            'active' => ['type' => 'boolean'],
            'is_default' => ['type' => 'boolean'],
            'currencies' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Subset of the driver currencies; null = all of them.'],
            'capabilities' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['redirect', 'return_verify', 'webhook', 'off_session', 'refunds', 'refund_webhooks', 'webhook_registration', 'setup']]],
            'credentials' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Masked hints only: secret values as ••••1234, non-secret ones in full.'],
            'webhook_url' => ['type' => ['string', 'null'], 'description' => 'Where the gateway sends webhooks (drivers with the webhook capability); registered automatically by drivers with webhook_registration.'],
            'webhook_registration' => [
                'type' => ['object', 'null'],
                'description' => 'The webhook the platform created at the gateway; null = registered by you (or not at all).',
                'properties' => [
                    'status' => ['type' => 'string', 'enum' => ['registered', 'failed']],
                    'endpoint' => ['type' => ['string', 'null'], 'description' => "The gateway's id of the endpoint (we_..., WH-...)."],
                    'error' => ['type' => ['string', 'null'], 'description' => 'Why the last registration failed.'],
                    'updated' => ['type' => 'integer', 'format' => 'unix-time'],
                ],
            ],
            'return_url' => ['type' => ['string', 'null'], 'description' => 'Prefix of the per-payment return URLs (drivers with return_verify); some gateways ask you to allow it.'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'driver', 'name', 'active'],
    ],
    'PaymentGatewayCreateParams' => [
        'type' => 'object',
        'properties' => [
            'driver' => ['type' => 'string', 'description' => 'An installed driver, see GET /v1/payment_gateways/drivers.'],
            'name' => ['type' => 'string', 'maxLength' => 100],
            'credentials' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 4096], 'description' => 'The fields the driver lists; required ones must be present.'],
            'active' => ['type' => 'boolean'],
            'is_default' => ['type' => 'boolean', 'description' => 'Setting it clears the flag on the other connections of this mode.'],
            'currencies' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3]],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['driver', 'credentials'],
    ],
    'PaymentGatewayUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 100],
            'credentials' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 4096], 'description' => 'Merged: a given field replaces the stored value, an empty one removes it.'],
            'active' => ['type' => 'boolean'],
            'is_default' => ['type' => 'boolean'],
            'currencies' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3]],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'PaymentGatewayDriver' => [
        'type' => 'object',
        'properties' => [
            'object' => ['type' => 'string', 'enum' => ['payment_gateway_driver']],
            'id' => ['type' => 'string', 'example' => 'zarinpal'],
            'label' => ['type' => 'string'],
            'description' => ['type' => ['string', 'null']],
            'credentials' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'label' => ['type' => 'string'],
                        'secret' => ['type' => 'boolean'],
                        'required' => ['type' => 'boolean'],
                        'help' => ['type' => ['string', 'null']],
                    ],
                ],
            ],
            'currencies' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'null = any currency.'],
            'minimum_amounts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'Smallest amount per currency, in minor units.'],
            'capabilities' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['redirect', 'return_verify', 'webhook', 'off_session', 'refunds', 'refund_webhooks', 'webhook_registration', 'setup']]],
            'test_mode' => ['type' => 'string', 'enum' => ['simulated', 'gateway_sandbox'], 'description' => 'What test-mode connections of this driver do: simulated by the built-in sandbox (no call to the gateway), or the official sandbox of the gateway.'],
        ],
    ],
    'Refund' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 're_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['refund'],
            ],
            'livemode' => ['type' => 'boolean'],
            'payment' => ['type' => 'string'],
            'invoice' => [
                'type' => ['string', 'null'],
            ],
            'customer' => [
                'type' => ['string', 'null'],
            ],
            'amount' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'succeeded', 'failed', 'canceled'],
            ],
            'reference' => ['type' => 'string', 'description' => 'Your refund id at the processor.'],
            'issued_via' => [
                'type' => 'string',
                'enum' => ['gateway', 'mirrored', 'recorded'],
                'description' => "gateway: issued through the payment's connection; mirrored: made at the gateway and recorded from its webhook; recorded: recorded by you. Not a Stripe field. Gateway and mirrored refunds of a connection with refund_webhooks (Stripe, PayPal) change status only from its webhooks.",
            ],
            'reason' => [
                'type' => ['string', 'null'],
                'enum' => ['duplicate', 'fraudulent', 'requested_by_customer', 'other', null],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'description' => 'A refund you issued elsewhere and recorded here. No money moves.',
    ],
    'RefundCreateParams' => [
        'type' => 'object',
        'properties' => [
            'reference' => ['type' => 'string', 'description' => "Your refund id at the processor. Omit it to issue the refund through the payment's gateway (capability refunds)."],
            'amount' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'Defaults to the unrefunded remainder of what the gateway collected: the payment amount, or provider_details.reported_amount (in reported_currency) for an amount_mismatch payment.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'succeeded'],
            ],
            'reason' => [
                'type' => 'string',
                'enum' => ['duplicate', 'fraudulent', 'requested_by_customer', 'other'],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'RefundUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'status' => [
                'type' => 'string',
                'enum' => ['succeeded', 'failed', 'canceled'],
            ],
        ],
        'required' => ['status'],
    ],
    'Account' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'description' => 'acct_...'],
            'object' => ['type' => 'string', 'enum' => ['account']],
            'name' => ['type' => 'string'],
            'email' => ['type' => ['string', 'null'], 'description' => 'Support email, the sender of customer emails.'],
            'country' => ['type' => ['string', 'null'], 'description' => 'Two-letter ISO country code, null until set in the dashboard.'],
            'default_currency' => ['type' => 'string', 'description' => 'Lowercase three-letter code used when a request names no currency.'],
            'settings' => [
                'type' => 'object',
                'properties' => [
                    'locale' => ['type' => 'string', 'enum' => ['en', 'fa']],
                    'timezone' => ['type' => 'string'],
                    'persian_digits' => ['type' => 'boolean'],
                    'irr_display' => ['type' => 'string', 'enum' => ['irr', 'irt']],
                    'branding' => [
                        'type' => 'object',
                        'description' => 'Set in the dashboard (Settings > Account > Branding), the same in test and live mode. Stripe returns file ids for icon and logo; here they are public image URLs.',
                        'properties' => [
                            'icon' => ['type' => ['string', 'null'], 'description' => 'URL of the square icon (PNG or JPEG).'],
                            'logo' => ['type' => ['string', 'null'], 'description' => 'URL of the logo (PNG or JPEG).'],
                            'primary_color' => ['type' => ['string', 'null'], 'description' => 'Brand color, #rrggbb.'],
                            'secondary_color' => ['type' => ['string', 'null'], 'description' => 'Accent color, #rrggbb.'],
                        ],
                    ],
                ],
            ],
            'sandbox' => [
                'type' => 'object',
                'description' => 'Test mode is the sandbox: its data is deleted on this schedule while API keys, webhook endpoints, payment gateways, the customer portal, billing and tax settings are kept.',
                'properties' => [
                    'reset_interval' => ['type' => 'string', 'description' => 'never, daily, weekly, monthly or a number of days.'],
                    'last_reset_at' => ['type' => ['integer', 'null']],
                    'next_reset_at' => ['type' => ['integer', 'null']],
                ],
            ],
            'live_mode' => [
                'type' => 'object',
                'description' => 'Whether the platform approved live mode.',
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'requested_at' => ['type' => ['integer', 'null']],
                    'approved_at' => ['type' => ['integer', 'null']],
                ],
            ],
            'suspended' => ['type' => 'boolean'],
            'suspended_at' => ['type' => ['integer', 'null']],
            'created' => ['type' => 'integer'],
        ],
    ],
    'BillingSettings' => [
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['billing_settings'],
            ],
            'livemode' => ['type' => 'boolean'],
            'renewal_grace_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 168, 'default' => 24],
            'payment_request_interval_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48, 'default' => 6],
            'dunning_retry_days' => [
                'type' => 'array',
                'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
                'maxItems' => 8,
                'default' => [1, 3, 5, 7],
                'description' => 'Strictly ascending days after the grace window.',
            ],
            'dunning_max_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'default' => 14],
            'final_action' => [
                'type' => 'string',
                'enum' => ['cancel', 'unpaid', 'keep_past_due'],
                'default' => 'cancel',
            ],
            'mark_uncollectible' => ['type' => 'boolean', 'default' => false],
            'access_cutoff_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 90, 'default' => null, 'description' => 'Days after dunning starts when a past_due subscription loses entitlements while payment requests continue. Below dunning_max_days; null = never.'],
            'incomplete_expiry_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 72, 'default' => 23],
            'invoice_prefix' => ['type' => 'string', 'maxLength' => 12, 'default' => 'INV'],
            'customer_emails' => [
                'type' => 'object',
                'properties' => [
                    'invoice.finalized' => ['type' => 'boolean'],
                    'invoice.payment_failed' => ['type' => 'boolean'],
                    'invoice.paid' => ['type' => 'boolean'],
                    'credit_note.created' => ['type' => 'boolean'],
                    'customer.subscription.trial_will_end' => ['type' => 'boolean'],
                    'customer.subscription.deleted' => ['type' => 'boolean'],
                    'invoice.payment_requested' => [
                        'type' => ['boolean', 'null'],
                        'description' => 'null = only send_invoice invoices, true = all, false = never.',
                    ],
                    'invoice.upcoming' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Renewal reminder, renewal_reminder_days before an active or past_due subscription renews for a positive amount.',
                    ],
                    'payment_method.card_expiring' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Once per card and expiry, in the month before the card a live subscription is charged to expires.',
                    ],
                    'refund.succeeded' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Refund receipt when a refund is recorded as succeeded or a pending one succeeds.',
                    ],
                ],
            ],
            'renewal_reminder_days' => [
                'type' => 'integer',
                'enum' => [3, 7, 15, 30],
                'default' => 7,
                'description' => 'Days before a renewal that the invoice.upcoming customer email is sent.',
            ],
            'late_usage' => [
                'type' => 'string',
                'enum' => ['invoice_next', 'record'],
                'default' => 'invoice_next',
                'description' => 'Usage that changes after its invoice was finalized (late or cancelled meter events): its difference goes on the next invoice, or is only recorded. Either way a billing.usage_correction is created.',
            ],
        ],
    ],
    'BillingSettingsUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'renewal_grace_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 168, 'default' => 24],
            'payment_request_interval_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48, 'default' => 6],
            'dunning_retry_days' => [
                'type' => 'array',
                'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
                'maxItems' => 8,
                'default' => [1, 3, 5, 7],
                'description' => 'Strictly ascending days after the grace window.',
            ],
            'dunning_max_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'default' => 14],
            'final_action' => [
                'type' => 'string',
                'enum' => ['cancel', 'unpaid', 'keep_past_due'],
                'default' => 'cancel',
            ],
            'mark_uncollectible' => ['type' => 'boolean', 'default' => false],
            'access_cutoff_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 90, 'default' => null, 'description' => 'Days after dunning starts when a past_due subscription loses entitlements while payment requests continue. Below dunning_max_days; null = never.'],
            'incomplete_expiry_hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 72, 'default' => 23],
            'invoice_prefix' => ['type' => 'string', 'maxLength' => 12, 'default' => 'INV'],
            'customer_emails' => [
                'type' => 'object',
                'properties' => [
                    'invoice.finalized' => ['type' => 'boolean'],
                    'invoice.payment_failed' => ['type' => 'boolean'],
                    'invoice.paid' => ['type' => 'boolean'],
                    'credit_note.created' => ['type' => 'boolean'],
                    'customer.subscription.trial_will_end' => ['type' => 'boolean'],
                    'customer.subscription.deleted' => ['type' => 'boolean'],
                    'invoice.payment_requested' => [
                        'type' => ['boolean', 'null'],
                        'description' => 'null = only send_invoice invoices, true = all, false = never.',
                    ],
                    'invoice.upcoming' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Renewal reminder, renewal_reminder_days before an active or past_due subscription renews for a positive amount.',
                    ],
                    'payment_method.card_expiring' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Once per card and expiry, in the month before the card a live subscription is charged to expires.',
                    ],
                    'refund.succeeded' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Refund receipt when a refund is recorded as succeeded or a pending one succeeds.',
                    ],
                ],
            ],
            'renewal_reminder_days' => [
                'type' => 'integer',
                'enum' => [3, 7, 15, 30],
                'default' => 7,
                'description' => 'Days before a renewal that the invoice.upcoming customer email is sent.',
            ],
            'late_usage' => ['type' => 'string', 'enum' => ['invoice_next', 'record'], 'default' => 'invoice_next'],
        ],
        'description' => 'Only the fields you send change.',
    ],
    'Feature' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'feat_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['entitlements.feature'],
            ],
            'active' => ['type' => 'boolean'],
            'livemode' => ['type' => 'boolean'],
            'lookup_key' => ['type' => 'string', 'maxLength' => 80],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'name' => ['type' => 'string', 'maxLength' => 80],
        ],
    ],
    'FeatureCreateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 80],
            'lookup_key' => ['type' => 'string', 'maxLength' => 80],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
        'required' => ['name', 'lookup_key'],
    ],
    'FeatureUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 80],
            'active' => ['type' => 'boolean'],
            'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
    ],
    'ProductFeature' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'prodft_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['product_feature'],
            ],
            'entitlement_feature' => ['$ref' => '#/components/schemas/Feature'],
            'livemode' => ['type' => 'boolean'],
        ],
    ],
    'ProductFeatureCreateParams' => [
        'type' => 'object',
        'properties' => [
            'entitlement_feature' => ['type' => 'string', 'description' => 'Id of an active feature (feat_...).'],
        ],
        'required' => ['entitlement_feature'],
    ],
    'ActiveEntitlement' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'ent_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['entitlements.active_entitlement'],
            ],
            'feature' => [
                'description' => 'Feature id, or the Feature object when expanded.',
                'oneOf' => [['type' => 'string'], ['$ref' => '#/components/schemas/Feature']],
            ],
            'livemode' => ['type' => 'boolean'],
            'lookup_key' => ['type' => 'string'],
        ],
    ],
    'ActiveEntitlementSummary' => [
        'description' => 'The `data.object` of `entitlements.active_entitlement_summary.updated`: the customer\'s complete set of features after the change (`data.previous_attributes.entitlements` holds the set before).',
        'type' => 'object',
        'properties' => [
            'object' => [
                'type' => 'string',
                'enum' => ['entitlements.active_entitlement_summary'],
            ],
            'customer' => ['type' => 'string'],
            'entitlements' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/ListObject'],
                    [
                        'type' => 'object',
                        'properties' => [
                            'data' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/ActiveEntitlement'],
                            ],
                        ],
                    ],
                ],
            ],
            'livemode' => ['type' => 'boolean'],
        ],
    ],
    'Event' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'evt_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['event'],
            ],
            'api_version' => [
                'type' => ['string', 'null'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'data' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'object',
                        'description' => 'The resource, serialized exactly as the API returns it (customer.* carries a Customer, invoice.* an Invoice, ...).',
                    ],
                    'previous_attributes' => [
                        'type' => 'object',
                        'description' => 'Old values of changed fields on *.updated events.',
                    ],
                ],
                'required' => ['object'],
            ],
            'livemode' => ['type' => 'boolean'],
            'object_version' => [
                'type' => ['integer', 'null'],
                'description' => 'Not in Stripe. Rises by one with every event about data.object.id, in commit order: keep the highest seen per object and drop an event with a lower one.',
            ],
            'pending_webhooks' => ['type' => 'integer'],
            'request' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => ['string', 'null'],
                    ],
                    'idempotency_key' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'type' => ['type' => 'string', 'example' => 'invoice.payment_requested'],
        ],
        'required' => ['id', 'object', 'created', 'data', 'type'],
    ],
    'WebhookEndpoint' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'we_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['webhook_endpoint'],
            ],
            'api_version' => [
                'type' => ['string', 'null'],
                'description' => 'The API version events for this endpoint are rendered in; null uses the current one.',
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'disabled_reason' => [
                'type' => ['string', 'null'],
                'enum' => ['manual', 'failing', null],
            ],
            'enabled_events' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'livemode' => ['type' => 'boolean'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'previous_secret_expires_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'secret' => [
                'type' => 'string',
                'description' => 'whsec_... Only returned on create, rotate_secret and when the URL changes.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['enabled', 'disabled'],
            ],
            'url' => ['type' => 'string'],
        ],
        'required' => ['id', 'object', 'enabled_events', 'status', 'url'],
    ],
    'WebhookEndpointCreateParams' => [
        'type' => 'object',
        'properties' => [
            'url' => [
                'type' => 'string',
                'maxLength' => 2048,
                'description' => 'Live mode: https, public host name, port 443, 8443 or 1024-65535.',
            ],
            'enabled_events' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'example' => 'invoice.*'],
                'minItems' => 1,
                'maxItems' => 100,
                'description' => 'Exact types, family.* or *.',
            ],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'api_version' => ['type' => 'string', 'description' => 'Only the current API version is accepted. Cannot be changed later.'],
        ],
        'required' => ['url', 'enabled_events'],
    ],
    'WebhookEndpointUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'url' => [
                'type' => 'string',
                'maxLength' => 2048,
                'description' => 'Live mode: https, public host name, port 443, 8443 or 1024-65535.',
            ],
            'enabled_events' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'example' => 'invoice.*'],
                'minItems' => 1,
                'maxItems' => 100,
                'description' => 'Exact types, family.* or *.',
            ],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'disabled' => ['type' => 'boolean', 'description' => 'Pause or resume delivery.'],
        ],
        'description' => 'Changing url generates (and returns) a new secret.',
    ],
    'RotateSecretParams' => [
        'type' => 'object',
        'properties' => [
            'expire_current_secret_in_hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 24, 'default' => 24],
        ],
    ],
    'WebhookDelivery' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'whd_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['webhook_delivery'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'event' => ['type' => 'string'],
            'webhook_endpoint' => ['type' => 'string'],
            'livemode' => ['type' => 'boolean'],
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'succeeded', 'failed'],
            ],
            'trigger' => ['type' => 'string', 'description' => 'auto (event and test deliveries) or manual (resends).'],
            'attempt_count' => ['type' => 'integer'],
            'error' => [
                'type' => ['string', 'null'],
            ],
            'response_status' => [
                'type' => ['integer', 'null'],
            ],
            'next_attempt_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'last_attempt_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'succeeded_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'abandoned_at' => [
                'type' => ['integer', 'null'],
                'format' => 'unix-time',
            ],
            'attempts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'object' => [
                            'type' => 'string',
                            'enum' => ['webhook_delivery_attempt'],
                        ],
                        'attempt_number' => ['type' => 'integer'],
                        'created' => ['type' => 'integer', 'format' => 'unix-time'],
                        'request_url' => ['type' => 'string'],
                        'resolved_ip' => [
                            'type' => ['string', 'null'],
                        ],
                        'http_status' => [
                            'type' => ['integer', 'null'],
                        ],
                        'error' => [
                            'type' => ['string', 'null'],
                        ],
                        'response_body' => [
                            'type' => ['string', 'null'],
                        ],
                        'duration_ms' => [
                            'type' => ['integer', 'null'],
                        ],
                    ],
                ],
                'description' => 'Only present with expand[]=attempts.',
            ],
        ],
    ],
    'EventResendParams' => [
        'type' => 'object',
        'properties' => [
            'webhook_endpoint' => ['type' => 'string'],
        ],
        'required' => ['webhook_endpoint'],
    ],
    'TestClock' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'clock_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['test_helpers.test_clock'],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'deletes_after' => ['type' => 'integer', 'format' => 'unix-time'],
            'frozen_time' => ['type' => 'integer', 'format' => 'unix-time'],
            'livemode' => ['type' => 'boolean'],
            'name' => [
                'type' => ['string', 'null'],
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['ready', 'advancing', 'internal_failure'],
            ],
            'status_details' => [
                'type' => ['object', 'null'],
                'properties' => [
                    'advancing' => [
                        'type' => 'object',
                        'properties' => [
                            'target_frozen_time' => ['type' => 'integer', 'format' => 'unix-time'],
                        ],
                    ],
                ],
            ],
        ],
        'required' => ['id', 'object', 'frozen_time', 'status'],
    ],
    'TestClockCreateParams' => [
        'type' => 'object',
        'properties' => [
            'frozen_time' => ['type' => 'integer', 'format' => 'unix-time'],
            'name' => ['type' => 'string', 'maxLength' => 256],
        ],
        'required' => ['frozen_time'],
    ],
    'TestClockAdvanceParams' => [
        'type' => 'object',
        'properties' => [
            'frozen_time' => [
                'type' => 'integer',
                'format' => 'unix-time',
                'description' => 'Must be later than the current frozen_time.',
            ],
        ],
        'required' => ['frozen_time'],
    ],
    'ReportRun' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'frr_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['reporting.report_run']],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'error' => ['type' => ['string', 'null'], 'description' => 'Set when status is failed.'],
            'livemode' => ['type' => 'boolean'],
            'parameters' => [
                'type' => 'object',
                'description' => 'The effective parameters: defaults are filled in.',
                'properties' => [
                    'interval_start' => ['type' => 'integer', 'format' => 'unix-time'],
                    'interval_end' => ['type' => 'integer', 'format' => 'unix-time'],
                    'currency' => ['type' => 'string'],
                    'columns' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
            'report_type' => ['type' => 'string', 'enum' => ['revenue.monthly', 'mrr.monthly', 'invoices.itemized', 'payments.itemized', 'subscriptions.itemized', 'customers.itemized']],
            'result' => [
                'type' => ['object', 'null'],
                'description' => 'The CSV file, once the run succeeded. expires_at is when the signed url stops working (null in event snapshots, whose url needs an API key).',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'object' => ['type' => 'string', 'enum' => ['file']],
                    'created' => ['type' => 'integer', 'format' => 'unix-time'],
                    'expires_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
                    'filename' => ['type' => 'string'],
                    'purpose' => ['type' => 'string', 'enum' => ['finance_report_run']],
                    'size' => ['type' => 'integer'],
                    'title' => ['type' => 'string'],
                    'type' => ['type' => 'string', 'enum' => ['csv']],
                    'url' => ['type' => 'string', 'format' => 'uri'],
                ],
            ],
            'status' => ['type' => 'string', 'enum' => ['pending', 'succeeded', 'failed']],
            'succeeded_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'report_type', 'status'],
    ],
    'ReportRunCreateParams' => [
        'type' => 'object',
        'properties' => [
            'report_type' => ['type' => 'string', 'enum' => ['revenue.monthly', 'mrr.monthly', 'invoices.itemized', 'payments.itemized', 'subscriptions.itemized', 'customers.itemized']],
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'interval_start' => ['type' => 'integer', 'format' => 'unix-time', 'description' => 'Monthly reports default to 11 months before the month of interval_end; itemized reports to the beginning.'],
                    'interval_end' => ['type' => 'integer', 'format' => 'unix-time', 'description' => 'Defaults to now. Must be later than interval_start.'],
                    'currency' => ['type' => 'string', 'description' => 'Three-letter code. Without it itemized reports list every currency and monthly reports one row group per currency.'],
                    'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Columns of the report type, in the order wanted. Defaults to all.'],
                ],
            ],
        ],
        'required' => ['report_type'],
    ],
    'CheckoutSessionLineItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'li_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['item'],
            ],
            'amount_subtotal' => ['type' => 'integer'],
            'amount_discount' => ['type' => 'integer'],
            'amount_tax' => ['type' => 'integer'],
            'amount_total' => ['type' => 'integer'],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'description' => [
                'type' => ['string', 'null'],
            ],
            'price' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Price'],
                ],
                'description' => 'Id, or the full Price object when expanded.',
            ],
            'quantity' => ['type' => 'integer'],
        ],
    ],
    'CheckoutSession' => [
        'type' => 'object',
        'properties' => [
            'custom_text' => ['$ref' => '#/components/schemas/CustomText'],
            'shipping_address_collection' => ['$ref' => '#/components/schemas/ShippingAddressCollection'],
            'consent_collection' => ['$ref' => '#/components/schemas/ConsentCollection'],
            'phone_number_collection' => [
                'type' => 'object',
                'description' => 'enabled: the hosted page asks for a phone number; it lands in customer_details.phone and on a customer the checkout creates.',
                'properties' => ['enabled' => ['type' => 'boolean']],
            ],
            'id' => ['type' => 'string', 'example' => 'cs_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['checkout.session'],
            ],
            'livemode' => ['type' => 'boolean'],
            'mode' => [
                'type' => 'string',
                'enum' => ['subscription', 'payment', 'setup'],
                'description' => 'setup: the customer saves a payment method at the gateway (Stripe Checkout in setup mode); nothing is charged and payment_status is no_payment_required.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['open', 'complete', 'expired'],
            ],
            'payment_status' => [
                'type' => 'string',
                'enum' => ['paid', 'unpaid', 'no_payment_required'],
            ],
            'ui_mode' => ['type' => 'string'],
            'payment_link' => [
                'type' => ['string', 'null'],
                'description' => 'Id of the payment link that created the session.',
            ],
            'url' => [
                'type' => ['string', 'null'],
                'description' => "Hosted page; send the customer here. In setup mode the gateway's own page (checkout.stripe.com). Null once the session is complete or expired.",
            ],
            'payment_gateway' => [
                'type' => ['string', 'null'],
                'description' => 'Not a Stripe field. Setup mode: the connection (pgw_...) the session runs on.',
            ],
            'payment_method' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/PaymentMethod'],
                    ['type' => 'null'],
                ],
                'description' => 'Not a Stripe field (Stripe puts it on the SetupIntent). Setup mode: the payment method the session saved, once complete; the full object with expand[]=payment_method.',
            ],
            'success_url' => ['type' => 'string'],
            'cancel_url' => [
                'type' => ['string', 'null'],
            ],
            'client_reference_id' => [
                'type' => ['string', 'null'],
            ],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Customer object when expanded.',
            ],
            'customer_email' => [
                'type' => ['string', 'null'],
            ],
            'customer_details' => [
                'type' => ['object', 'null'],
            ],
            'shipping_details' => ['$ref' => '#/components/schemas/ShippingDetails'],
            'collected_information' => [
                'type' => ['object', 'null'],
                'properties' => ['shipping_details' => ['$ref' => '#/components/schemas/ShippingDetails']],
            ],
            'consent' => [
                'type' => ['object', 'null'],
                'description' => 'After completion: terms_of_service is accepted when consent_collection asked for it.',
                'properties' => ['promotions' => ['type' => 'null'], 'terms_of_service' => ['type' => 'string', 'enum' => ['accepted']]],
            ],
            'subscription' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Subscription'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Subscription object when expanded.',
            ],
            'invoice' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Invoice'],
                    ['type' => 'null'],
                ],
                'description' => 'Id, or the full Invoice object when expanded.',
            ],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'amount_subtotal' => [
                'type' => ['integer', 'null'],
            ],
            'amount_total' => [
                'type' => ['integer', 'null'],
            ],
            'total_details' => [
                'type' => 'object',
                'properties' => [
                    'amount_discount' => ['type' => 'integer'],
                    'amount_shipping' => ['type' => 'integer'],
                    'amount_tax' => ['type' => 'integer'],
                ],
            ],
            'discounts' => [
                'type' => 'array',
                'items' => ['type' => 'object'],
            ],
            'allow_promotion_codes' => [
                'type' => ['boolean', 'null'],
            ],
            'payment_method_collection' => [
                'type' => ['string', 'null'],
            ],
            'billing_address_collection' => [
                'type' => ['string', 'null'],
            ],
            'automatic_tax' => ['type' => 'object'],
            'locale' => [
                'type' => ['string', 'null'],
            ],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'line_items' => [
                'type' => 'object',
                'properties' => [
                    'object' => [
                        'type' => 'string',
                        'enum' => ['list'],
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/CheckoutSessionLineItem'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'required' => ['object', 'data', 'has_more', 'url'],
                'description' => 'Only present with expand[]=line_items.',
            ],
        ],
        'required' => ['id', 'object', 'mode', 'status', 'url'],
    ],
    'CheckoutSessionCreateParams' => [
        'type' => 'object',
        'properties' => [
            'custom_text' => ['$ref' => '#/components/schemas/CustomTextParams'],
            'shipping_address_collection' => ['$ref' => '#/components/schemas/ShippingAddressCollection'],
            'consent_collection' => ['$ref' => '#/components/schemas/ConsentCollectionParams'],
            'phone_number_collection' => [
                'type' => 'object',
                'description' => 'enabled: the hosted page asks for a phone number; it lands in customer_details.phone and on a customer the checkout creates.',
                'properties' => ['enabled' => ['type' => 'boolean']],
            ],
            'mode' => [
                'type' => 'string',
                'enum' => ['subscription', 'payment', 'setup'],
                'description' => 'payment sells one-time prices only (an invoice is created and handed to the merchant for collection); subscription needs a recurring price. setup opens Stripe Checkout in setup mode for `customer` (required) so they save a card; it takes only customer, success_url, cancel_url, payment_gateway, currency, client_reference_id, metadata and expires_at, and no line_items.',
            ],
            'payment_gateway' => [
                'type' => 'string',
                'maxLength' => 40,
                'description' => 'Not a Stripe parameter. Setup mode only: the connection (pgw_...) to save the card at. Default: the connection that already knows the customer, else the one of their default payment method, else the default or only connection that can (Stripe). 400 payment_gateway_unavailable when none can.',
            ],
            'customer_creation' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
                'description' => 'Payment mode only (default if_required). if_required keeps a buyer without a customer as a hidden guest customer: no customer on the session, not listed, no customer.created event.',
            ],
            'ui_mode' => [
                'type' => 'string',
                'enum' => ['hosted_page', 'hosted'],
            ],
            'line_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                        'tax_rates' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5, 'description' => 'Manual tax rates of this item; cannot be combined with automatic_tax.'],
                        'adjustable_quantity' => [
                            'type' => 'object',
                            'properties' => [
                                'enabled' => ['type' => 'boolean'],
                                'minimum' => ['type' => 'integer'],
                                'maximum' => ['type' => 'integer'],
                            ],
                            'required' => ['enabled'],
                        ],
                    ],
                    'required' => ['price'],
                ],
                'minItems' => 1,
            ],
            'success_url' => ['type' => 'string'],
            'cancel_url' => ['type' => 'string'],
            'customer' => ['type' => 'string'],
            'customer_email' => ['type' => 'string', 'maxLength' => 800],
            'client_reference_id' => ['type' => 'string', 'maxLength' => 200],
            'allow_promotion_codes' => ['type' => 'boolean'],
            'discounts' => [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                'maxItems' => 1,
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'trial_period_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 730],
                    'trial_end' => ['type' => 'integer', 'format' => 'unix-time'],
                    'trial_settings' => [
                        'type' => 'object',
                        'properties' => [
                            'end_behavior' => [
                                'type' => 'object',
                                'properties' => [
                                    'missing_payment_method' => [
                                        'type' => 'string',
                                        'enum' => ['cancel', 'create_invoice', 'pause'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'billing_cycle_anchor' => ['type' => 'integer', 'format' => 'unix-time'],
                    'proration_behavior' => [
                        'type' => 'string',
                        'enum' => ['create_prorations', 'none'],
                    ],
                ],
            ],
            'payment_method_collection' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
            ],
            'billing_address_collection' => [
                'type' => 'string',
                'enum' => ['auto', 'required'],
            ],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'locale' => ['type' => 'string', 'maxLength' => 20],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['mode', 'success_url'],
        'description' => 'Pass customer or customer_email.',
    ],
    'BillingPortalConfiguration' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'bpc_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['billing_portal.configuration'],
            ],
            'active' => ['type' => 'boolean'],
            'application' => ['type' => 'null'],
            'business_profile' => [
                'type' => 'object',
                'properties' => [
                    'headline' => [
                        'type' => ['string', 'null'],
                    ],
                    'privacy_policy_url' => [
                        'type' => ['string', 'null'],
                    ],
                    'terms_of_service_url' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'default_return_url' => [
                'type' => ['string', 'null'],
            ],
            'features' => ['type' => 'object'],
            'is_default' => ['type' => 'boolean'],
            'livemode' => ['type' => 'boolean'],
            'login_page' => [
                'type' => 'object',
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'url' => [
                        'type' => ['string', 'null'],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'name' => [
                'type' => ['string', 'null'],
            ],
            'updated' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'BillingPortalConfigurationParams' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'active' => ['type' => 'boolean'],
            'default_return_url' => ['type' => 'string'],
            'business_profile' => [
                'type' => 'object',
                'properties' => [
                    'headline' => ['type' => 'string'],
                    'privacy_policy_url' => ['type' => 'string'],
                    'terms_of_service_url' => ['type' => 'string'],
                ],
            ],
            'features' => [
                'type' => 'object',
                'properties' => [
                    'customer_update' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                            'allowed_updates' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'string',
                                    'enum' => [
                                        'address',
                                        'email',
                                        'name',
                                        'phone',
                                        'shipping',
                                        'tax_id',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'invoice_history' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                        ],
                    ],
                    'payment_method_update' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                        ],
                    ],
                    'subscription_cancel' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                            'mode' => [
                                'type' => 'string',
                                'enum' => ['at_period_end', 'immediately'],
                            ],
                            'proration_behavior' => [
                                'type' => 'string',
                                'enum' => ['create_prorations', 'none', 'always_invoice'],
                            ],
                            'cancellation_reason' => [
                                'type' => 'object',
                                'properties' => [
                                    'enabled' => ['type' => 'boolean'],
                                    'options' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'string',
                                            'enum' => [
                                                'customer_service',
                                                'low_quality',
                                                'missing_features',
                                                'other',
                                                'switched_service',
                                                'too_complex',
                                                'too_expensive',
                                                'unused',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'subscription_update' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                            'default_allowed_updates' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'string',
                                    'enum' => ['price', 'quantity', 'promotion_code'],
                                ],
                            ],
                            'products' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'product' => ['type' => 'string'],
                                        'prices' => [
                                            'type' => 'array',
                                            'items' => ['type' => 'string'],
                                        ],
                                        'adjustable_quantity' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'enabled' => ['type' => 'boolean'],
                                                'minimum' => ['type' => 'integer'],
                                                'maximum' => ['type' => 'integer'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'proration_behavior' => [
                                'type' => 'string',
                                'enum' => ['create_prorations', 'none', 'always_invoice'],
                            ],
                            'billing_cycle_anchor' => [
                                'type' => 'string',
                                'enum' => ['now', 'unchanged'],
                            ],
                            'schedule_at_period_end' => [
                                'type' => 'object',
                                'properties' => [
                                    'conditions' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'type' => [
                                                    'type' => 'string',
                                                    'enum' => [
                                                        'decreasing_item_amount',
                                                        'shortening_interval',
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'trial_update_behavior' => [
                                'type' => 'string',
                                'enum' => ['continue_trial', 'end_trial'],
                            ],
                        ],
                    ],
                    'subscription_pause' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'BillingPortalSession' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'bps_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['billing_portal.session'],
            ],
            'configuration' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/BillingPortalConfiguration'],
                ],
                'description' => 'Id, or the full BillingPortalConfiguration object when expanded.',
            ],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'customer' => ['type' => 'string'],
            'flow' => [
                'type' => ['object', 'null'],
            ],
            'livemode' => ['type' => 'boolean'],
            'locale' => [
                'type' => ['string', 'null'],
            ],
            'on_behalf_of' => ['type' => 'null'],
            'return_url' => [
                'type' => ['string', 'null'],
            ],
            'url' => [
                'type' => 'string',
                'description' => 'One-time portal link for the customer.',
            ],
        ],
        'required' => ['id', 'object', 'customer', 'url'],
    ],
    'BillingPortalSessionCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'configuration' => ['type' => 'string'],
            'return_url' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'flow_data' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => [
                            'subscription_cancel',
                            'subscription_update',
                            'subscription_update_confirm',
                            'customer_update',
                        ],
                    ],
                    'after_completion' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => [
                                'type' => 'string',
                                'enum' => ['hosted_confirmation', 'portal_homepage', 'redirect'],
                            ],
                            'redirect' => [
                                'type' => 'object',
                                'properties' => [
                                    'return_url' => ['type' => 'string'],
                                ],
                            ],
                            'hosted_confirmation' => [
                                'type' => 'object',
                                'properties' => [
                                    'custom_message' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                    'subscription_cancel' => [
                        'type' => 'object',
                        'properties' => [
                            'subscription' => ['type' => 'string'],
                        ],
                    ],
                    'subscription_update' => [
                        'type' => 'object',
                        'properties' => [
                            'subscription' => ['type' => 'string'],
                        ],
                    ],
                    'subscription_update_confirm' => [
                        'type' => 'object',
                        'properties' => [
                            'subscription' => ['type' => 'string'],
                            'items' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'id' => ['type' => 'string'],
                                        'price' => ['type' => 'string'],
                                        'quantity' => ['type' => 'integer'],
                                    ],
                                    'required' => ['id'],
                                ],
                                'maxItems' => 1,
                            ],
                            'discounts' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/DiscountParam'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'required' => ['customer'],
    ],
    'CustomText' => [
        'type' => 'object',
        'description' => 'Each part is {message} or null.',
        'properties' => [
            'after_submit' => ['type' => ['object', 'null'], 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]]],
            'shipping_address' => ['type' => ['object', 'null'], 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]]],
            'submit' => ['type' => ['object', 'null'], 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]]],
            'terms_of_service_acceptance' => ['type' => ['object', 'null'], 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]]],
        ],
    ],
    'CustomTextParams' => [
        'type' => 'object',
        'description' => 'Shown on the hosted checkout page and rendered as escaped text. An empty message (or empty string) removes a part on update.',
        'properties' => [
            'after_submit' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]], 'description' => 'Below the pay button.'],
            'shipping_address' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]], 'description' => 'Above the shipping address fields; needs shipping_address_collection.'],
            'submit' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]], 'description' => 'Next to the pay button.'],
            'terms_of_service_acceptance' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string', 'maxLength' => 1200]], 'description' => 'Replaces the default agreement text of the terms checkbox; needs consent_collection[terms_of_service]=required.'],
        ],
    ],
    'ShippingAddressCollection' => [
        'type' => ['object', 'null'],
        'description' => 'The hosted page asks for a shipping address in one of these countries; it lands in shipping_details and on a customer the checkout creates (an existing customer keeps its shipping). An empty string on update removes it.',
        'properties' => [
            'allowed_countries' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2 code, any case, stored uppercase.']],
        ],
    ],
    'ConsentCollection' => [
        'type' => ['object', 'null'],
        'properties' => [
            'payment_method_reuse_agreement' => ['type' => 'null'],
            'promotions' => ['type' => 'string', 'enum' => ['none']],
            'terms_of_service' => ['type' => 'string', 'enum' => ['none', 'required']],
        ],
    ],
    'ConsentCollectionParams' => [
        'type' => 'object',
        'description' => 'terms_of_service=required shows a required checkbox. It needs the terms of service URL of the account (Settings > Account) or custom_text[terms_of_service_acceptance]. promotions and payment_method_reuse_agreement are refused (parameter_unsupported). An empty string on update removes it.',
        'properties' => [
            'terms_of_service' => ['type' => 'string', 'enum' => ['none', 'required']],
        ],
    ],
    'ShippingDetails' => [
        'type' => ['object', 'null'],
        'properties' => [
            'address' => ['$ref' => '#/components/schemas/Address'],
            'name' => ['type' => 'string'],
        ],
    ],
    'PaymentLink' => [
        'type' => 'object',
        'properties' => [
            'custom_text' => ['$ref' => '#/components/schemas/CustomText'],
            'shipping_address_collection' => ['$ref' => '#/components/schemas/ShippingAddressCollection'],
            'consent_collection' => ['$ref' => '#/components/schemas/ConsentCollection'],
            'phone_number_collection' => [
                'type' => 'object',
                'description' => 'enabled: the hosted page asks for a phone number; it lands in customer_details.phone and on a customer the checkout creates.',
                'properties' => ['enabled' => ['type' => 'boolean']],
            ],
            'inactive_message' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Shown on the page visitors get when the link is deactivated or its completed_sessions limit is reached. An empty string on update removes it.'],
            'restrictions' => [
                'type' => ['object', 'null'],
                'description' => 'Null when no limit is set.',
                'properties' => ['completed_sessions' => ['type' => 'object', 'properties' => [
                    'count' => ['type' => 'integer', 'readOnly' => true, 'description' => 'Sessions completed through the link so far (also counted before a limit was set).'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Once count reaches the limit the link opens no session and completes none (open ones answer 410), until the limit is raised or removed.'],
                ]]],
            ],
            'id' => ['type' => 'string', 'example' => 'plink_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['payment_link'],
            ],
            'active' => ['type' => 'boolean'],
            'after_completion' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['redirect', 'hosted_confirmation'],
                    ],
                    'hosted_confirmation' => [
                        'type' => ['object', 'null'],
                        'properties' => ['custom_message' => ['type' => ['string', 'null']]],
                    ],
                    'redirect' => [
                        'type' => ['object', 'null'],
                        'properties' => ['url' => ['type' => 'string']],
                    ],
                ],
            ],
            'allow_promotion_codes' => ['type' => 'boolean'],
            'automatic_tax' => ['type' => 'object'],
            'billing_address_collection' => [
                'type' => 'string',
                'enum' => ['auto', 'required'],
            ],
            'currency' => [
                'type' => ['string', 'null'],
                'description' => 'Lowercase ISO 4217 code.',
                'minLength' => 3,
                'maxLength' => 3,
                'example' => 'usd',
            ],
            'customer_creation' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
                'description' => 'Applies to links that only sell one-time prices; subscription links always create a customer.',
            ],
            'livemode' => ['type' => 'boolean'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'payment_method_collection' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'description' => ['type' => ['string', 'null']],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                    'trial_period_days' => ['type' => ['integer', 'null']],
                    'trial_settings' => ['type' => ['object', 'null']],
                ],
            ],
            'url' => [
                'type' => 'string',
                'description' => 'Public URL on APP_URL. Opening it creates a Checkout Session and redirects to its hosted page.',
            ],
            'line_items' => [
                'type' => 'object',
                'properties' => [
                    'object' => ['type' => 'string', 'enum' => ['list']],
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/PaymentLinkItem'],
                    ],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
                'description' => 'Only present with expand[]=line_items.',
            ],
        ],
        'required' => ['id', 'object', 'active', 'url'],
    ],
    'PaymentLinkItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'li_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['item'],
            ],
            'adjustable_quantity' => [
                'type' => 'object',
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'minimum' => ['type' => ['integer', 'null']],
                    'maximum' => ['type' => ['integer', 'null']],
                ],
                'description' => 'Not part of the Stripe item object; shown here because payment links own it.',
            ],
            'amount_discount' => ['type' => 'integer'],
            'amount_subtotal' => ['type' => 'integer'],
            'amount_tax' => ['type' => 'integer'],
            'amount_total' => ['type' => 'integer'],
            'currency' => ['type' => ['string', 'null']],
            'description' => ['type' => ['string', 'null']],
            'price' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Price'],
                ],
                'description' => 'Id, or the full Price object when expanded.',
            ],
            'quantity' => ['type' => ['integer', 'null']],
            'tax_rates' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tax rate ids of the item (not part of the Stripe item object).'],
        ],
    ],
    'PaymentLinkCreateParams' => [
        'type' => 'object',
        'properties' => [
            'custom_text' => ['$ref' => '#/components/schemas/CustomTextParams'],
            'shipping_address_collection' => ['$ref' => '#/components/schemas/ShippingAddressCollection'],
            'consent_collection' => ['$ref' => '#/components/schemas/ConsentCollectionParams'],
            'phone_number_collection' => [
                'type' => 'object',
                'description' => 'enabled: the hosted page asks for a phone number; it lands in customer_details.phone and on a customer the checkout creates.',
                'properties' => ['enabled' => ['type' => 'boolean']],
            ],
            'inactive_message' => ['type' => 'string', 'maxLength' => 500],
            'restrictions' => [
                'type' => 'object',
                'properties' => ['completed_sessions' => ['type' => 'object', 'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000000, 'description' => 'Empty string on update removes the limit.'],
                ]]],
            ],
            'line_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'quantity' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => 999999,
                            'description' => 'Defaults to 1; omit for metered prices.',
                        ],
                        'adjustable_quantity' => [
                            'type' => 'object',
                            'properties' => [
                                'enabled' => ['type' => 'boolean'],
                                'minimum' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'default' => 0],
                                'maximum' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999, 'default' => 99],
                            ],
                            'required' => ['enabled'],
                        ],
                        'tax_rates' => [
                            'type' => 'array',
                            'maxItems' => 5,
                            'items' => ['type' => 'string'],
                            'description' => 'Tax rate ids applied to this item, as on invoices; not with automatic_tax. An empty string on update clears them.',
                        ],
                    ],
                    'required' => ['price'],
                ],
                'minItems' => 1,
                'maxItems' => 20,
            ],
            'active' => ['type' => 'boolean'],
            'allow_promotion_codes' => ['type' => 'boolean'],
            'after_completion' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['redirect', 'hosted_confirmation'],
                    ],
                    'redirect' => [
                        'type' => 'object',
                        'properties' => ['url' => ['type' => 'string', 'maxLength' => 2048]],
                    ],
                    'hosted_confirmation' => [
                        'type' => 'object',
                        'properties' => ['custom_message' => ['type' => 'string', 'maxLength' => 500]],
                    ],
                ],
                'required' => ['type'],
            ],
            'automatic_tax' => [
                'type' => 'object',
                'properties' => ['enabled' => ['type' => 'boolean']],
                'description' => 'Taxes every checkout session the link opens with the tax registrations and rules of the account; the buyer is asked for an address.',
            ],
            'customer_creation' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
                'description' => 'Only for links that sell one-time prices: if_required keeps the buyer a hidden guest customer, always creates a listed customer.',
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code. Every price must have an amount in it (the price currency or a currency option).',
                'minLength' => 3,
                'maxLength' => 3,
            ],
            'billing_address_collection' => [
                'type' => 'string',
                'enum' => ['auto', 'required'],
            ],
            'payment_method_collection' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'trial_period_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 730],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                    'trial_settings' => [
                        'type' => 'object',
                        'properties' => [
                            'end_behavior' => [
                                'type' => 'object',
                                'properties' => [
                                    'missing_payment_method' => [
                                        'type' => 'string',
                                        'enum' => ['cancel', 'create_invoice', 'pause'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['line_items'],
    ],
    'PaymentLinkUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'custom_text' => ['$ref' => '#/components/schemas/CustomTextParams'],
            'shipping_address_collection' => ['$ref' => '#/components/schemas/ShippingAddressCollection'],
            'consent_collection' => ['$ref' => '#/components/schemas/ConsentCollectionParams'],
            'phone_number_collection' => [
                'type' => 'object',
                'description' => 'enabled: the hosted page asks for a phone number; it lands in customer_details.phone and on a customer the checkout creates.',
                'properties' => ['enabled' => ['type' => 'boolean']],
            ],
            'inactive_message' => ['type' => 'string', 'maxLength' => 500],
            'restrictions' => [
                'type' => 'object',
                'properties' => ['completed_sessions' => ['type' => 'object', 'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000000, 'description' => 'Empty string on update removes the limit.'],
                ]]],
            ],
            'line_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999999],
                        'adjustable_quantity' => [
                            'type' => 'object',
                            'properties' => [
                                'enabled' => ['type' => 'boolean'],
                                'minimum' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999],
                                'maximum' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999],
                            ],
                            'required' => ['enabled'],
                        ],
                        'tax_rates' => [
                            'type' => 'array',
                            'maxItems' => 5,
                            'items' => ['type' => 'string'],
                            'description' => 'Tax rate ids applied to this item, as on invoices; not with automatic_tax. An empty string on update clears them.',
                        ],
                    ],
                    'required' => ['id'],
                ],
            ],
            'active' => ['type' => 'boolean'],
            'allow_promotion_codes' => ['type' => 'boolean'],
            'after_completion' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['redirect', 'hosted_confirmation'],
                    ],
                    'redirect' => [
                        'type' => 'object',
                        'properties' => ['url' => ['type' => 'string', 'maxLength' => 2048]],
                    ],
                    'hosted_confirmation' => [
                        'type' => 'object',
                        'properties' => ['custom_message' => ['type' => 'string', 'maxLength' => 500]],
                    ],
                ],
                'required' => ['type'],
            ],
            'automatic_tax' => [
                'type' => 'object',
                'properties' => ['enabled' => ['type' => 'boolean']],
                'description' => 'Taxes every checkout session the link opens with the tax registrations and rules of the account; the buyer is asked for an address.',
            ],
            'customer_creation' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
                'description' => 'Only for links that sell one-time prices: if_required keeps the buyer a hidden guest customer, always creates a listed customer.',
            ],
            'currency' => [
                'type' => 'string',
                'description' => 'Lowercase ISO 4217 code. Every price must have an amount in it (the price currency or a currency option).',
                'minLength' => 3,
                'maxLength' => 3,
            ],
            'billing_address_collection' => [
                'type' => 'string',
                'enum' => ['auto', 'required'],
            ],
            'payment_method_collection' => [
                'type' => 'string',
                'enum' => ['always', 'if_required'],
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'trial_period_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 730],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'description' => 'Absent keys stay untouched; metadata merges (an empty value removes a key).',
    ],
    'PricingTable' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'prctbl_01hx...'],
            'object' => [
                'type' => 'string',
                'enum' => ['pricing_table'],
            ],
            'active' => ['type' => 'boolean'],
            'allow_promotion_codes' => ['type' => 'boolean'],
            'allowed_origins' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Websites allowed to frame the page (CSP frame-ancestors).',
            ],
            'appearance' => [
                'type' => 'object',
                'description' => 'Custom colors (#rrggbb, lowercase) or null for the default theme. A background color also sets matching text colors and replaces dark mode.',
                'properties' => [
                    'background_color' => ['type' => ['string', 'null'], 'pattern' => '^#[0-9a-f]{6}$'],
                    'primary_color' => ['type' => ['string', 'null'], 'pattern' => '^#[0-9a-f]{6}$', 'description' => 'Buttons, the highlighted column and the interval toggle.'],
                ],
            ],
            'columns' => [
                'type' => 'array',
                'maxItems' => 4,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'product' => ['type' => 'string'],
                        'highlighted' => ['type' => 'boolean'],
                        'features' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                        'button_text' => ['type' => ['string', 'null']],
                        'prices' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'price' => ['type' => 'string'],
                                    'payment_link' => ['type' => 'string'],
                                    'button_text' => ['type' => ['string', 'null'], 'description' => 'Overrides the column button_text for this price.'],
                                    'trial_period_days' => ['type' => ['integer', 'null'], 'description' => 'Set on the generated payment link as subscription_data.trial_period_days.'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'embed_code' => ['type' => 'string', 'description' => 'HTML snippet that embeds the table.'],
            'livemode' => ['type' => 'boolean'],
            'name' => ['type' => 'string'],
            'public_token' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
        'required' => ['id', 'object', 'name', 'url'],
    ],
    'PaymentMethod' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'pm_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['payment_method']],
            'livemode' => ['type' => 'boolean'],
            'type' => ['type' => 'string', 'enum' => ['card', 'external']],
            'provider' => ['type' => 'string', 'example' => 'external'],
            'payment_gateway' => ['type' => ['string', 'null'], 'description' => 'Not a Stripe field. The connection whose token this is (pgw_...); off-session charges go through it.'],
            'provider_reference' => ['type' => 'string', 'description' => 'Not a Stripe field. The gateway token that is charged for off-session payments (Stripe pm_..., PayPal vault id, a bank mandate).'],
            'origin' => [
                'type' => 'string',
                'enum' => ['checkout', 'setup', 'gateway', 'api'],
                'description' => 'Not a Stripe field. Where the method came from: checkout (saved with a payment the customer agreed to save it for), setup (a setup session or a SetupIntent), gateway (added at the gateway and mirrored from its signed webhook), api (POST /v1/payment_methods).',
            ],
            'card' => [
                'type' => 'object',
                'description' => 'Display details of a card token (type=card only).',
                'properties' => [
                    'brand' => ['type' => 'string', 'example' => 'visa'],
                    'last4' => ['type' => 'string', 'example' => '4242'],
                    'exp_month' => ['type' => 'integer'],
                    'exp_year' => ['type' => 'integer'],
                ],
            ],
            'billing_details' => ['$ref' => '#/components/schemas/PaymentMethodBillingDetails'],
            'customer' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Customer'],
                    ['type' => 'null'],
                ],
                'description' => 'Id (null while not attached), or the full Customer object when expanded.',
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
        ],
    ],
    'PaymentMethodBillingDetails' => [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => ['string', 'null'], 'maxLength' => 256],
            'email' => ['type' => ['string', 'null'], 'maxLength' => 512],
            'phone' => ['type' => ['string', 'null'], 'maxLength' => 20],
            'address' => [
                'type' => 'object',
                'properties' => [
                    'city' => ['type' => ['string', 'null'], 'maxLength' => 100],
                    'country' => ['type' => ['string', 'null'], 'minLength' => 2, 'maxLength' => 2],
                    'line1' => ['type' => ['string', 'null'], 'maxLength' => 200],
                    'line2' => ['type' => ['string', 'null'], 'maxLength' => 200],
                    'postal_code' => ['type' => ['string', 'null'], 'maxLength' => 30],
                    'state' => ['type' => ['string', 'null'], 'maxLength' => 100],
                ],
            ],
        ],
    ],
    'PaymentMethodCreateParams' => [
        'type' => 'object',
        'properties' => [
            'type' => ['type' => 'string', 'enum' => ['card', 'external']],
            'provider' => [
                'type' => 'string',
                'pattern' => '^[a-z0-9][a-z0-9_.-]{0,39}$',
                'description' => 'Required for external; defaults to BILLING_PAYMENT_PROVIDER for card. Only the `external` gateway can charge a token off session.',
            ],
            'payment_gateway' => ['type' => 'string', 'maxLength' => 40, 'description' => 'A payment gateway connection (pgw_...) that issued the token; sets provider to its driver.'],
            'provider_reference' => ['type' => 'string', 'maxLength' => 191, 'description' => 'The provider token (card token, bank mandate). Unique per provider.'],
            'card' => [
                'type' => 'object',
                'description' => 'Required for card, not allowed otherwise. Display details only.',
                'properties' => [
                    'brand' => ['type' => 'string', 'maxLength' => 20],
                    'last4' => ['type' => 'string', 'pattern' => '^\\d{4}$'],
                    'exp_month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    'exp_year' => ['type' => 'integer', 'minimum' => 2000, 'maximum' => 2200],
                ],
                'required' => ['brand', 'last4', 'exp_month', 'exp_year'],
            ],
            'billing_details' => ['$ref' => '#/components/schemas/PaymentMethodBillingDetails'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
        'required' => ['type', 'provider_reference'],
    ],
    'PaymentMethodUpdateParams' => [
        'type' => 'object',
        'properties' => [
            'billing_details' => ['$ref' => '#/components/schemas/PaymentMethodBillingDetails'],
            'card' => [
                'type' => 'object',
                'description' => 'Card payment methods only.',
                'properties' => [
                    'exp_month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    'exp_year' => ['type' => 'integer', 'minimum' => 2000, 'maximum' => 2200],
                ],
            ],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'PaymentMethodAttachParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string', 'maxLength' => 64],
        ],
        'required' => ['customer'],
    ],
    'QuoteLineItem' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'li_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['item']],
            'amount_subtotal' => ['type' => 'integer'],
            'amount_discount' => ['type' => 'integer'],
            'amount_tax' => ['type' => 'integer'],
            'amount_total' => ['type' => 'integer'],
            'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3, 'example' => 'usd'],
            'description' => ['type' => ['string', 'null']],
            'price' => [
                'oneOf' => [['type' => 'string'], ['$ref' => '#/components/schemas/Price']],
                'description' => 'Id, or the full Price object when expanded.',
            ],
            'quantity' => ['type' => ['integer', 'null']],
        ],
    ],
    'QuoteTotals' => [
        'type' => 'object',
        'properties' => [
            'amount_subtotal' => ['type' => 'integer'],
            'amount_total' => ['type' => 'integer'],
            'total_details' => [
                'type' => 'object',
                'properties' => [
                    'amount_discount' => ['type' => 'integer'],
                    'amount_shipping' => ['type' => 'integer'],
                    'amount_tax' => ['type' => 'integer'],
                ],
            ],
            'interval' => ['type' => 'string', 'enum' => ['day', 'week', 'month', 'year'], 'description' => 'Recurring totals only.'],
            'interval_count' => ['type' => 'integer', 'description' => 'Recurring totals only.'],
        ],
    ],
    'Quote' => [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'example' => 'qt_01hx...'],
            'object' => ['type' => 'string', 'enum' => ['quote']],
            'livemode' => ['type' => 'boolean'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'open', 'accepted', 'canceled'], 'description' => 'A quote past expires_at is canceled.'],
            'number' => ['type' => ['string', 'null'], 'example' => 'QT-INV-0001-1', 'description' => 'Assigned on finalize: QT-<invoice prefix>-<quote sequence>-<revision>.'],
            'customer' => ['oneOf' => [['type' => 'string'], ['$ref' => '#/components/schemas/Customer']]],
            'subscription' => ['oneOf' => [['type' => ['string', 'null']], ['$ref' => '#/components/schemas/Subscription']]],
            'invoice' => ['oneOf' => [['type' => ['string', 'null']], ['$ref' => '#/components/schemas/Invoice']]],
            'from_quote' => [
                'type' => ['object', 'null'],
                'properties' => ['is_revision' => ['type' => 'boolean'], 'quote' => ['type' => 'string']],
            ],
            'collection_method' => ['type' => 'string', 'enum' => ['charge_automatically', 'send_invoice']],
            'currency' => ['type' => 'string', 'example' => 'usd'],
            'days_until_due' => ['type' => ['integer', 'null']],
            'invoice_settings' => ['type' => 'object', 'properties' => ['days_until_due' => ['type' => ['integer', 'null']]]],
            'header' => ['type' => ['string', 'null']],
            'description' => ['type' => ['string', 'null']],
            'footer' => ['type' => ['string', 'null']],
            'discounts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/DiscountParam']],
            'amount_subtotal' => ['type' => 'integer', 'description' => 'All line items, one period of each recurring item.'],
            'amount_total' => ['type' => 'integer'],
            'total_details' => [
                'type' => 'object',
                'properties' => [
                    'amount_discount' => ['type' => 'integer'],
                    'amount_shipping' => ['type' => 'integer'],
                    'amount_tax' => ['type' => 'integer'],
                ],
            ],
            'computed' => [
                'type' => 'object',
                'properties' => [
                    'recurring' => ['oneOf' => [['$ref' => '#/components/schemas/QuoteTotals'], ['type' => 'null']]],
                    'upfront' => ['$ref' => '#/components/schemas/QuoteTotals'],
                ],
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'description' => ['type' => 'string'],
                    'trial_period_days' => ['type' => 'integer'],
                    'effective_date' => ['type' => 'integer', 'format' => 'unix-time'],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                ],
            ],
            'status_transitions' => [
                'type' => 'object',
                'properties' => [
                    'finalized_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
                    'accepted_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
                    'canceled_at' => ['type' => ['integer', 'null'], 'format' => 'unix-time'],
                ],
            ],
            'automatic_tax' => ['type' => 'object', 'description' => '`enabled` and `status` (complete or requires_location_inputs).'],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'hosted_quote_url' => ['type' => ['string', 'null'], 'description' => 'Customer page (/q/{token}) while the quote is open or accepted.'],
            'pdf_url' => ['type' => ['string', 'null']],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'created' => ['type' => 'integer', 'format' => 'unix-time'],
            'line_items' => [
                'type' => 'object',
                'description' => 'Only when expanded.',
                'properties' => [
                    'object' => ['type' => 'string', 'enum' => ['list']],
                    'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/QuoteLineItem']],
                    'has_more' => ['type' => 'boolean'],
                    'url' => ['type' => 'string'],
                ],
            ],
        ],
        'required' => ['id', 'object', 'status', 'customer'],
    ],
    'QuoteCreateParams' => [
        'type' => 'object',
        'properties' => [
            'customer' => ['type' => 'string'],
            'line_items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'description' => 'Exactly one of price and price_data.',
                    'properties' => [
                        'price' => ['type' => 'string'],
                        'price_data' => [
                            'type' => 'object',
                            'description' => 'A throwaway price kept out of the catalog; product must be an existing product id.',
                            'properties' => [
                                'currency' => ['type' => 'string'],
                                'product' => ['type' => 'string'],
                                'unit_amount' => ['type' => 'integer'],
                                'unit_amount_decimal' => ['type' => 'string'],
                                'recurring' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'interval' => ['type' => 'string', 'enum' => ['day', 'week', 'month', 'year']],
                                        'interval_count' => ['type' => 'integer'],
                                    ],
                                ],
                                'tax_behavior' => ['type' => 'string', 'enum' => ['inclusive', 'exclusive', 'unspecified']],
                            ],
                            'required' => ['currency', 'product'],
                        ],
                        'quantity' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
                'maxItems' => 40,
            ],
            'discounts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/DiscountParam'], 'maxItems' => 5],
            'collection_method' => ['type' => 'string', 'enum' => ['charge_automatically', 'send_invoice']],
            'days_until_due' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365],
            'invoice_settings' => [
                'type' => 'object',
                'properties' => ['days_until_due' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365]],
            ],
            'subscription_data' => [
                'type' => 'object',
                'properties' => [
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'trial_period_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 730],
                    'effective_date' => ['type' => 'integer', 'format' => 'unix-time', 'description' => 'Future date: the subscription is created on acceptance as a trial that ends on this date.'],
                    'metadata' => ['$ref' => '#/components/schemas/Metadata'],
                ],
            ],
            'header' => ['type' => 'string', 'maxLength' => 50],
            'description' => ['type' => 'string', 'maxLength' => 500],
            'footer' => ['type' => 'string', 'maxLength' => 500],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time', 'description' => 'Defaults to 30 days from creation; at most one year ahead.'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
            'automatic_tax' => [
                'type' => 'object',
                'description' => 'Tax the quote with automatic tax. Finalizing needs a customer tax location and locks the result.',
                'properties' => ['enabled' => ['type' => 'boolean']],
                'required' => ['enabled'],
            ],
            'from_quote' => [
                'type' => 'object',
                'description' => 'Create the draft as a copy of a quote that is not canceled. A revision (is_revision true) needs an open quote; finalizing it cancels the open quote of the chain, accepting any quote of the chain cancels the others.',
                'properties' => ['quote' => ['type' => 'string'], 'is_revision' => ['type' => 'boolean']],
                'required' => ['quote'],
            ],
        ],
        'required' => ['customer', 'line_items'],
    ],
    'QuoteUpdateParams' => [
        'type' => 'object',
        'description' => 'Same fields as creation, all optional (except from_quote, which is creation only, and customer, which cannot change); line_items and discounts replace the current ones.',
        'properties' => [
            'customer' => ['type' => 'string'],
            'line_items' => ['type' => 'array', 'items' => ['type' => 'object']],
            'discounts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/DiscountParam'], 'maxItems' => 5],
            'collection_method' => ['type' => 'string', 'enum' => ['charge_automatically', 'send_invoice']],
            'days_until_due' => ['type' => 'integer'],
            'invoice_settings' => ['type' => 'object', 'properties' => ['days_until_due' => ['type' => 'integer']]],
            'subscription_data' => ['type' => 'object'],
            'automatic_tax' => ['type' => 'object', 'properties' => ['enabled' => ['type' => 'boolean']]],
            'header' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'footer' => ['type' => 'string'],
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time'],
            'metadata' => ['$ref' => '#/components/schemas/Metadata'],
        ],
    ],
    'QuoteFinalizeParams' => [
        'type' => 'object',
        'properties' => [
            'expires_at' => ['type' => 'integer', 'format' => 'unix-time', 'description' => 'A new expiry: in the future, at most one year ahead.'],
        ],
    ],
];
