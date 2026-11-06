<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Settled invoice payments. */
class InvoicePaymentService extends AbstractService
{
    /**
     * GET /v1/invoice_payments
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/invoice_payments', $params, $opts);
    }

    /**
     * GET /v1/invoice_payments/{payment}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $payment, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/invoice_payments/%s', $payment), $params, $opts);
    }
}
