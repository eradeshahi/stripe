<?php

namespace App\Billing\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Only active while the billing engine runs (Clock::engineScoped): wall-time runs must never touch
 * clock customers, a clock run must touch nothing else. API requests are unaffected.
 */
final class ClockScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $scope = app(Clock::class)->engineScope();

        if ($scope === null) {
            return;
        }

        $column = $model->qualifyColumn('customer_id');

        if ($scope[0] === null) {
            // Test clocks exist only in test mode (TestClockService::forAttachment): live runs need no filter.
            if (app(BillingContext::class)->active() && app(BillingContext::class)->livemode()) {
                return;
            }

            // Correlated, not NOT IN (...): beside an OR the planner materializes the subquery with a full customers scan.
            $builder->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customers')->whereColumn('customers.id', $column)->whereNotNull('test_clock_id'));

            return;
        }

        $builder->whereIn($column, fn ($q) => $q->select('id')->from('customers')->where('test_clock_id', $scope[0]));
    }
}
