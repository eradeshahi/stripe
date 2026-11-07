<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Billing\Exceptions\BillingException;
use Illuminate\Http\Request;

trait RejectsUnknownParameters
{
    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $ignored  accepted for Stripe compatibility, never stored
     */
    protected function rejectUnknown(Request $request, array $allowed, array $ignored = []): void
    {
        foreach (array_keys($request->except(['expand'])) as $param) {
            if (! in_array($param, [...$allowed, ...$ignored], true)) {
                throw new BillingException('Received unknown parameter: :param', param: $param, errorCode: 'parameter_unknown', replace: ['param' => $param]);
            }
        }
    }
}
