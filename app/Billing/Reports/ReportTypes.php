<?php

namespace App\Billing\Reports;

/** The report types of POST /v1/reporting/report_runs: title and ordered CSV columns of each. */
final class ReportTypes
{
    public const MONTHLY = ['revenue.monthly', 'mrr.monthly'];

    private const TYPES = [
        'revenue.monthly' => [
            'title' => 'Revenue by month',
            'columns' => ['month', 'currency', 'invoices_paid', 'gross', 'refunds', 'credit_notes', 'net'],
        ],
        'mrr.monthly' => [
            'title' => 'MRR movements by month',
            'columns' => ['month', 'currency', 'new', 'expansion', 'contraction', 'churn', 'reactivation', 'net_new', 'mrr'],
        ],
        'invoices.itemized' => [
            'title' => 'Invoices',
            'columns' => [
                'invoice', 'number', 'customer', 'customer_email', 'subscription', 'status', 'billing_reason', 'collection_method',
                'currency', 'subtotal', 'discount', 'tax', 'total', 'amount_paid', 'amount_remaining', 'created', 'due_date', 'paid_at',
            ],
        ],
        'payments.itemized' => [
            'title' => 'Payments',
            'columns' => ['payment', 'invoice', 'customer', 'provider', 'provider_reference', 'status', 'currency', 'amount', 'refunded', 'failure_code', 'created'],
        ],
        'subscriptions.itemized' => [
            'title' => 'Subscriptions',
            'columns' => [
                'subscription', 'customer', 'status', 'currency', 'collection_method', 'mrr', 'start_date', 'current_period_start',
                'current_period_end', 'trial_end', 'cancel_at_period_end', 'canceled_at', 'ended_at', 'created',
            ],
        ],
        'customers.itemized' => [
            'title' => 'Customers',
            'columns' => ['customer', 'name', 'email', 'external_id', 'currency', 'balance', 'delinquent', 'tax_exempt', 'country', 'created'],
        ],
    ];

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::TYPES);
    }

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function title(string $type): string
    {
        return self::TYPES[$type]['title'];
    }

    /** @return list<string> */
    public static function columns(string $type): array
    {
        return self::TYPES[$type]['columns'];
    }

    public static function isMonthly(string $type): bool
    {
        return in_array($type, self::MONTHLY, true);
    }
}
