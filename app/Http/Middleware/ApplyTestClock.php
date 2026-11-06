<?php

namespace App\Http\Middleware;

use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Models\CheckoutSession;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\SubscriptionSchedule;
use App\Models\TestClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests that touch an object living on a test clock run at the clock's frozen time, so periods,
 * timestamps and events of that object are stamped in simulated time. The object is found through the
 * route parameters and the usual reference inputs; everything else (auth, idempotency) stays on wall time.
 */
class ApplyTestClock
{
    // Longest prefix first: sub_sched_ ids also start with sub_.
    private const OWNED = [
        'sub_sched' => SubscriptionSchedule::class,
        'sub' => Subscription::class,
        'in' => Invoice::class,
        'ii' => InvoiceItem::class,
        'cn' => CreditNote::class,
        'cs' => CheckoutSession::class,
        'pay' => Payment::class,
        're' => Refund::class,
        'qt' => Quote::class,
    ];

    private const REFERENCE_INPUTS = ['customer', 'subscription', 'invoice', 'from_subscription', 'from_quote.quote'];

    public function __construct(private readonly BillingContext $context, private readonly Clock $clock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $frozen = $this->context->livemode() ? null : $this->frozenTime($request);

        return $frozen ? $this->clock->at($frozen, fn () => $next($request)) : $next($request);
    }

    private function frozenTime(Request $request): ?CarbonImmutable
    {
        $references = array_map(fn ($value) => $value instanceof Model ? $value->getKey() : $value, $request->route()?->parameters() ?? []);

        foreach (self::REFERENCE_INPUTS as $name) {
            $references[] = $request->input($name);
        }

        $clockId = $request->input('test_clock');

        foreach ($references as $reference) {
            if (is_string($reference) && ($id = $this->clockOf($reference))) {
                $clockId = $id;

                break;
            }
        }

        return is_string($clockId) && str_starts_with($clockId, TestClock::ID_PREFIX.'_')
            ? TestClock::query()->find($clockId)?->frozen_time
            : null;
    }

    private function clockOf(string $id): ?string
    {
        if (str_starts_with($id, 'cus_')) {
            return Customer::withTrashed()->whereKey($id)->value('test_clock_id');
        }

        if (str_starts_with($id, SubscriptionItem::ID_PREFIX.'_')) {
            $id = SubscriptionItem::query()->whereKey($id)->value('subscription_id') ?? '';
        }

        $model = collect(self::OWNED)->first(fn (string $class, string $prefix) => str_starts_with($id, $prefix.'_'));
        $customerId = $model ? $model::query()->whereKey($id)->value('customer_id') : null;

        return $customerId ? Customer::withTrashed()->whereKey($customerId)->value('test_clock_id') : null;
    }
}
