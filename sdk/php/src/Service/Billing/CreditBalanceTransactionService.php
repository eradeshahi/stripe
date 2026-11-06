<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Credit balance transactions. */
class CreditBalanceTransactionService extends AbstractService
{
    /**
     * GET /v1/billing/credit_balance_transactions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing/credit_balance_transactions', $params, $opts);
    }

    /**
     * GET /v1/billing/credit_balance_transactions/{creditBalanceTransaction}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $creditBalanceTransaction, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing/credit_balance_transactions/%s', $creditBalanceTransaction), $params, $opts);
    }
}
