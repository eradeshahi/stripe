<?php

namespace BillingPlatform\Sdk\Transport;

use BillingPlatform\Sdk\Exception\ApiConnectionException;

interface TransportInterface
{
    /**
     * Perform one HTTP exchange. Return the response whatever its status; throw only when none was received.
     *
     * @throws ApiConnectionException
     */
    public function send(HttpRequest $request): HttpResponse;
}
