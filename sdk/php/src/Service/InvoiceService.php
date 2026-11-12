<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Invoices: lifecycle, payment reporting (pay, paymentFailed), previews and lines. */
class InvoiceService extends AbstractService
{
    /**
     * GET /v1/invoices
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/invoices', $params, $opts);
    }

    /**
     * GET /v1/invoices/search
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function search(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/invoices/search', $params, $opts);
    }

    /**
     * GET /v1/invoices/{invoice}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/invoices/%s', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/invoices', $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s', $invoice), $params, $opts);
    }

    /**
     * DELETE /v1/invoices/{invoice}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/invoices/%s', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/finalize
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function finalize(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/finalize', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/pay
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function pay(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/pay', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/payment_failed
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function paymentFailed(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/payment_failed', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/request_payment
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function requestPayment(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/request_payment', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/send
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function send(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/send', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/void
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function void(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/void', $invoice), $params, $opts);
    }

    /** stripe-php name of finalize(). */
    public function finalizeInvoice(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->finalize($invoice, $params, $opts);
    }

    /** stripe-php name of send(). */
    public function sendInvoice(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->send($invoice, $params, $opts);
    }

    /** stripe-php name of void(). */
    public function voidInvoice(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->void($invoice, $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/mark_uncollectible
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function markUncollectible(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/mark_uncollectible', $invoice), $params, $opts);
    }

    /**
     * GET /v1/invoices/upcoming
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function upcoming(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/invoices/upcoming', $params, $opts);
    }

    /**
     * POST /v1/invoices/create_preview
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function createPreview(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/invoices/create_preview', $params, $opts);
    }

    /**
     * GET /v1/invoices/{invoice}/lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allLines(string $invoice, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/invoices/%s/lines', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/lines/{line}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function updateLine(string $invoice, string $line, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/lines/%s', $invoice, $line), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/add_lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function addLines(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/add_lines', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/update_lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function updateLines(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/update_lines', $invoice), $params, $opts);
    }

    /**
     * POST /v1/invoices/{invoice}/remove_lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function removeLines(string $invoice, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoices/%s/remove_lines', $invoice), $params, $opts);
    }
}
