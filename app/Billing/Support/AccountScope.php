<?php

namespace App\Billing\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class AccountScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(BillingContext::class);

        if (! $context->active()) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder
            ->where($model->qualifyColumn('account_id'), $context->accountId())
            ->where($model->qualifyColumn('livemode'), $context->livemode());
    }
}
