<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Customers. */
class CustomerService extends AbstractService
{
    /**
     * GET /v1/customers
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/customers', $params, $opts);
    }

    /**
     * GET /v1/customers/search
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function search(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/customers/search', $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/customers/%s', $customer), $params, $opts);
    }

    /**
     * POST /v1/customers
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/customers', $params, $opts);
    }

    /**
     * POST /v1/customers/{customer}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/customers/%s', $customer), $params, $opts);
    }

    /**
     * DELETE /v1/customers/{customer}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/customers/%s', $customer), $params, $opts);
    }

    /**
     * DELETE /v1/customers/{customer}/discount
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function deleteDiscount(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/customers/%s/discount', $customer), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/balance_transactions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allBalanceTransactions(string $customer, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/customers/%s/balance_transactions', $customer), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/balance_transactions/{transaction}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieveBalanceTransaction(string $customer, string $transaction, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/customers/%s/balance_transactions/%s', $customer, $transaction), $params, $opts);
    }

    /**
     * POST /v1/customers/{customer}/balance_transactions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function createBalanceTransaction(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/customers/%s/balance_transactions', $customer), $params, $opts);
    }

    /**
     * POST /v1/customers/{customer}/balance_transactions/{transaction}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function updateBalanceTransaction(string $customer, string $transaction, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/customers/%s/balance_transactions/%s', $customer, $transaction), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/tax_ids
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allTaxIds(string $customer, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/customers/%s/tax_ids', $customer), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/tax_ids/{taxId}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieveTaxId(string $customer, string $taxId, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/customers/%s/tax_ids/%s', $customer, $taxId), $params, $opts);
    }

    /**
     * POST /v1/customers/{customer}/tax_ids
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function createTaxId(string $customer, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/customers/%s/tax_ids', $customer), $params, $opts);
    }

    /**
     * DELETE /v1/customers/{customer}/tax_ids/{taxId}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function deleteTaxId(string $customer, string $taxId, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/customers/%s/tax_ids/%s', $customer, $taxId), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/payment_methods
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allPaymentMethods(string $customer, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/customers/%s/payment_methods', $customer), $params, $opts);
    }

    /**
     * GET /v1/customers/{customer}/payment_methods/{paymentMethod}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrievePaymentMethod(string $customer, string $paymentMethod, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/customers/%s/payment_methods/%s', $customer, $paymentMethod), $params, $opts);
    }
}
