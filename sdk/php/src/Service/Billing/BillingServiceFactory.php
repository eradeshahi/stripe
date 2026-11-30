<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read MeterService $meters
 * @property-read MeterEventService $meterEvents
 * @property-read MeterEventAdjustmentService $meterEventAdjustments
 * @property-read CreditGrantService $creditGrants
 * @property-read CreditBalanceSummaryService $creditBalanceSummary
 * @property-read CreditBalanceTransactionService $creditBalanceTransactions
 * @property-read UsageCorrectionService $usageCorrections
 * @property-read DunningPolicyService $dunningPolicies
 */
class BillingServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'meters' => MeterService::class,
        'meterEvents' => MeterEventService::class,
        'meterEventAdjustments' => MeterEventAdjustmentService::class,
        'creditGrants' => CreditGrantService::class,
        'creditBalanceSummary' => CreditBalanceSummaryService::class,
        'creditBalanceTransactions' => CreditBalanceTransactionService::class,
        'usageCorrections' => UsageCorrectionService::class,
        'dunningPolicies' => DunningPolicyService::class,
    ];
}
