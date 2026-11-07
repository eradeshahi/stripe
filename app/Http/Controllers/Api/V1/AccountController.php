<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Support\BillingContext;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;

class AccountController extends Controller
{
    public function __construct(private readonly BillingContext $context) {}

    public function show(): AccountResource
    {
        return new AccountResource($this->context->account());
    }
}
