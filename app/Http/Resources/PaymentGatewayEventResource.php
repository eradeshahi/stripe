<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/** Event payloads of payment_gateway.*: the API shape without any credential data. */
class PaymentGatewayEventResource extends PaymentGatewayResource
{
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        unset($data['credentials']);

        return $data;
    }
}
