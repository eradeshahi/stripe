<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Credit notes. */
class CreditNoteService extends AbstractService
{
    /**
     * GET /v1/credit_notes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/credit_notes', $params, $opts);
    }

    /**
     * GET /v1/credit_notes/{note}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $note, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/credit_notes/%s', $note), $params, $opts);
    }

    /**
     * POST /v1/credit_notes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/credit_notes', $params, $opts);
    }

    /**
     * POST /v1/credit_notes/{note}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $note, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/credit_notes/%s', $note), $params, $opts);
    }

    /**
     * POST /v1/credit_notes/{note}/void
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function void(string $note, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/credit_notes/%s/void', $note), $params, $opts);
    }

    /** stripe-php name of void(). */
    public function voidCreditNote(string $note, array $params = [], array $opts = []): BillingObject
    {
        return $this->void($note, $params, $opts);
    }

    /**
     * GET /v1/credit_notes/preview
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function preview(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/credit_notes/preview', $params, $opts);
    }

    /**
     * GET /v1/credit_notes/preview/lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function previewLines(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/credit_notes/preview/lines', $params, $opts);
    }

    /**
     * GET /v1/credit_notes/{note}/lines
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allLines(string $note, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/credit_notes/%s/lines', $note), $params, $opts);
    }
}
