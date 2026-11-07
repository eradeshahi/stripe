<?php

namespace App\Billing\Services;

use App\Billing\Enums\CouponDuration;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\PriceCalculator;
use App\Models\Coupon;
use App\Models\Discount;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read-only billing analytics for the active BillingContext (account + mode); every query goes through the
 * tenant scope. One currency per call, no FX. Amounts are integer minor units.
 *
 * MRR counts active and past_due subscriptions only, normalizes licensed items to a month, excludes metered
 * items and tax, and subtracts discounts that recur (forever, or repeating while still running). Current
 * figures read live subscription rows; history (trend, new/churned) is replayed from subscription events.
 * Replayed history applies the subscription and item discounts each event snapshot lists, and the customer-level
 * discounts running at each moment (re-valued when one starts or ends), with the invoice's stacking rules.
 */
class MetricsService
{
    private const SCALE = 8;

    private const MONTHS = 12;

    private const COUNTED = [SubscriptionStatus::Active, SubscriptionStatus::PastDue];

    public const SUBSCRIPTION_EVENTS = [
        'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.resumed',
    ];

    /** @var array<string, ?Price> */
    private array $prices = [];

    /** @var array<string, ?Discount> */
    private array $discountRows = [];

    /** @var array<string, Collection<int, Discount>> customer-level discounts (ended ones too) by customer, during replay() */
    private array $customerDiscountRows = [];

    /** @return list<string> currencies of subscriptions (busiest first), then any other invoice currencies */
    public function currencies(): array
    {
        return Subscription::query()
            ->selectRaw('currency, count(*) as total')
            ->groupBy('currency')
            ->orderByDesc('total')
            ->pluck('currency')
            ->concat(Invoice::query()->distinct()->orderBy('currency')->pluck('currency'))
            ->map(fn ($currency) => strtolower((string) $currency))
            ->unique()->values()
            ->all();
    }

    /** Current MRR for one currency, without the event replay that overview() adds. */
    public function currentMrr(string $currency, ?CarbonImmutable $now = null): int
    {
        return $this->liveMrr(strtolower($currency), $now ?? CarbonImmutable::now())[0];
    }

    /**
     * Live-mode current MRR for many accounts at once (platform console): the queries depend on the number of
     * subscriptions (chunks of 500), never on the number of accounts. Same figures as currentMrr() per account.
     *
     * @param  list<string>  $accountIds
     * @return array<string, array<string, int>> account id => currency => MRR (zero MRR left out)
     */
    public function liveMrrForAccounts(array $accountIds, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $unscoped = fn ($query) => $query->withoutGlobalScopes();
        $byAccount = [];

        Subscription::withoutGlobalScopes()
            ->whereIn('account_id', $accountIds)->where('livemode', true)
            ->whereIn('status', self::COUNTED)
            ->with(['items' => $unscoped, 'items.price' => $unscoped, 'discounts' => $unscoped, 'discounts.coupon' => $unscoped])
            ->chunkById(500, function (Collection $subscriptions) use (&$byAccount, $now, $unscoped): void {
                $customerDiscounts = Discount::withoutGlobalScopes()->customerLevel()->activeAt($now)
                    ->whereIn('customer_id', $subscriptions->pluck('customer_id')->unique())
                    ->with(['coupon' => $unscoped])->get()->groupBy('customer_id');

                foreach ($subscriptions as $subscription) {
                    $byAccount[$subscription->account_id][$subscription->currency] = ($byAccount[$subscription->account_id][$subscription->currency] ?? 0)
                        + $this->subscriptionMrr($subscription, $customerDiscounts->get($subscription->customer_id, collect()), $now);
                }
            });

        return array_map(fn (array $byCurrency) => array_filter($byCurrency), $byAccount);
    }

    public function resolveCurrency(?string $requested = null): string
    {
        $currencies = $this->currencies();
        $requested = $requested ? strtolower($requested) : null;

        return $requested !== null && in_array($requested, $currencies, true) ? $requested : ($currencies[0] ?? 'usd');
    }

    /** @return array<string, mixed> */
    public function overview(?string $currency = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $currency = $this->resolveCurrency($currency);
        $monthStart = $now->startOfMonth();

        [$mrr, $subscribers] = $this->liveMrr($currency, $now);
        $history = $this->replay($currency, $monthStart->getTimestamp(), $this->trendEnds($now), until: $now->getTimestamp());

        $denominator = $history['start_active'] + $history['new'] + $history['reactivated'];
        $renewals = $this->upcomingRenewals(7, $now)->where('currency', $currency);

        return [
            'currency' => $currency,
            'mrr' => $mrr,
            'arr' => $mrr * 12,
            'active_subscribers' => $subscribers,
            'arpu' => $subscribers > 0 ? intdiv($mrr + intdiv($subscribers, 2), $subscribers) : 0,
            'new_subscribers' => $history['new'],
            'reactivated_subscribers' => $history['reactivated'],
            'churned_subscribers' => $history['churned'],
            'churn_rate' => $denominator > 0 ? round($history['churned'] / $denominator * 100, 1) : 0.0,
            'mrr_trend' => $this->trend($history['trend'], $mrr, $now),
            'past_due' => [
                'subscriptions' => Subscription::query()->where('status', SubscriptionStatus::PastDue)->where('currency', $currency)->count(),
                'invoices' => $this->overdueInvoices($now)->where('currency', $currency)->count(),
                'amount' => (int) $this->overdueInvoices($now)->where('currency', $currency)->sum('amount_remaining'),
            ],
            'revenue_30d' => (int) Invoice::query()
                ->where('status', InvoiceStatus::Paid)->where('currency', $currency)
                ->where('paid_at', '>=', $now->subDays(30))->where('paid_at', '<=', $now)
                ->sum('amount_paid'),
            'upcoming_renewals' => [
                'count' => (clone $renewals)->count(),
                'amount' => $this->renewalTotal($renewals),
            ],
        ];
    }

    /** Open invoices that are in dunning, past their due date, or have a reported failed payment. */
    public function overdueInvoices(?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();

        return Invoice::query()
            ->where('status', InvoiceStatus::Open)
            ->where(fn (Builder $query) => $query
                ->whereNotNull('dunning_started_at')
                ->orWhere('due_date', '<', $now)
                ->orWhereNotNull('last_payment_error'));
    }

    /**
     * Open invoice balances by whole days past due_date. A due date in the past counts as at least 1 day late.
     *
     * @return array{currency: string, total: int, invoices: int, buckets: list<array{key: string, label: string, invoices: int, amount: int}>}
     */
    public function arAging(?string $currency = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $currency = $this->resolveCurrency($currency);

        $buckets = [];
        foreach (['current' => 'Current', '1_30' => '1-30 days', '31_60' => '31-60 days', '61_90' => '61-90 days', '90_plus' => 'Over 90 days'] as $key => $label) {
            $buckets[$key] = ['key' => $key, 'label' => $label, 'invoices' => 0, 'amount' => 0];
        }

        $invoices = Invoice::query()
            ->where('status', InvoiceStatus::Open)->where('currency', $currency)->where('amount_remaining', '>', 0)
            ->select(['id', 'due_date', 'amount_remaining'])
            ->cursor();

        foreach ($invoices as $invoice) {
            $late = $invoice->due_date !== null && $invoice->due_date < $now
                ? max(1, intdiv($now->getTimestamp() - $invoice->due_date->getTimestamp(), 86400))
                : 0;

            $key = match (true) {
                $late === 0 => 'current',
                $late <= 30 => '1_30',
                $late <= 60 => '31_60',
                $late <= 90 => '61_90',
                default => '90_plus',
            };

            $buckets[$key]['invoices']++;
            $buckets[$key]['amount'] += (int) $invoice->amount_remaining;
        }

        return [
            'currency' => $currency,
            'total' => array_sum(array_column($buckets, 'amount')),
            'invoices' => array_sum(array_column($buckets, 'invoices')),
            'buckets' => array_values($buckets),
        ];
    }

    /**
     * Trials that ended in the last 30 days and how many of them went on to pay an invoice.
     *
     * @return array{ended: int, converted: int, rate: ?float}
     */
    public function trialConversion(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $ended = Subscription::query()->whereNotNull('trial_end')->whereBetween('trial_end', [$now->subDays(30), $now]);
        $converted = (clone $ended)->whereExists(fn ($query) => $query
            ->selectRaw('1')->from('invoices')
            ->whereColumn('invoices.subscription_id', 'subscriptions.id')
            ->where('invoices.status', InvoiceStatus::Paid->value)->where('invoices.amount_paid', '>', 0)
            ->whereColumn('invoices.paid_at', '>=', 'subscriptions.trial_end'));

        $total = $ended->count();
        $won = $converted->count();

        return ['ended' => $total, 'converted' => $won, 'rate' => $total > 0 ? round($won / $total * 100, 1) : null];
    }

    /** Subscriptions whose period ends within the window and that will actually renew. */
    public function upcomingRenewals(int $days = 7, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();

        return Subscription::query()
            ->whereIn('status', [...self::COUNTED, SubscriptionStatus::Trialing])
            ->whereBetween('current_period_end', [$now, $now->addDays($days)])
            ->where('cancel_at_period_end', false)
            ->where(fn (Builder $query) => $query->whereNull('cancel_at')->orWhereColumn('cancel_at', '>', 'current_period_end'));
    }

    /** Sum of renewalAmount() over a subscription query, read in chunks. */
    private function renewalTotal(Builder $subscriptions): int
    {
        $total = 0;

        $subscriptions->with('items.price')->chunkById(500, function (Collection $chunk) use (&$total): void {
            $total += $chunk->sum(fn (Subscription $subscription) => $this->renewalAmount($subscription));
        });

        return $total;
    }

    /** What the next period's licensed items cost before discounts and tax. */
    public function renewalAmount(Subscription $subscription): int
    {
        $subscription->loadMissing('items.price');

        return $subscription->items->sum(fn ($item) => $item->price->isMetered() || $item->quantity === null
            ? 0
            : $item->price->amountForQuantity($item->quantity, $subscription->currency));
    }

    /** @param  Collection<int, Discount>|null  $customerDiscounts  active customer-level discounts */
    public function subscriptionMrr(Subscription $subscription, ?Collection $customerDiscounts = null, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $subscription->loadMissing('items.price', 'discounts.coupon');
        $customerDiscounts ??= Discount::query()->customerLevel()->activeAt($now)
            ->where('customer_id', $subscription->customer_id)->with('coupon')->get();

        $running = $subscription->discounts->filter(fn (Discount $discount) => $discount->invoice_id === null
            && $discount->invoice_item_id === null && $discount->start <= $now && ($discount->end === null || $discount->end > $now));

        $lines = $subscription->items
            ->map(fn ($item) => $this->itemLine($this->line($item->price, $item->quantity, $subscription->currency), $this->specs($running->where('subscription_item_id', $item->id)), $subscription->currency))
            ->filter()->values()->all();

        // As on invoices, the subscription's own discounts win over the customer's.
        $own = $running->whereNull('subscription_item_id');

        return $this->mrrFrom($lines, $this->specs($own->isNotEmpty() ? $own : $customerDiscounts), $subscription->currency);
    }

    /**
     * @param  Collection<int, Discount>  $discounts
     * @return list<array{percent: ?float, amount: ?int, currency: ?string, products: list<string>}>
     */
    private function specs(Collection $discounts): array
    {
        return $discounts->sortBy('start')->map(fn (Discount $discount) => $this->spec($discount->coupon))->filter()->values()->all();
    }

    /** A line after its own item-level discounts. */
    private function itemLine(?array $line, array $specs, string $currency): ?array
    {
        return $line && $specs !== [] ? $this->discounted([$line], $specs, $currency)[0] : $line;
    }

    /** @return array{0: int, 1: int} [mrr, active subscribers] */
    private function liveMrr(string $currency, CarbonImmutable $now): array
    {
        // Chunked: every subscription with its items, prices and discounts must never be in memory at once.
        $perCustomer = [];

        Subscription::query()
            ->whereIn('status', self::COUNTED)->where('currency', $currency)
            ->with('items.price', 'discounts.coupon')
            ->chunkById(500, function (Collection $subscriptions) use (&$perCustomer, $now): void {
                $customerDiscounts = Discount::query()->customerLevel()->activeAt($now)
                    ->whereIn('customer_id', $subscriptions->pluck('customer_id')->unique())
                    ->with('coupon')->get()->groupBy('customer_id');

                foreach ($subscriptions as $subscription) {
                    $perCustomer[$subscription->customer_id] = ($perCustomer[$subscription->customer_id] ?? 0)
                        + $this->subscriptionMrr($subscription, $customerDiscounts->get($subscription->customer_id, collect()), $now);
                }
            });

        return [array_sum($perCustomer), count(array_filter($perCustomer, fn (int $mrr) => $mrr > 0))];
    }

    /**
     * MRR movements by month: new, expansion, contraction, churn (losses as positive numbers) and reactivation,
     * classified per customer like the subscriber counts of overview(). $from and $to bound the months listed.
     *
     * @return list<array{month: string, new: int, expansion: int, contraction: int, churn: int, reactivation: int, net_new: int, mrr: int}>
     */
    public function mrrMovements(string $currency, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $currency = strtolower($currency);
        $months = [];
        $cursor = $from->startOfMonth();

        while ($cursor <= $to) {
            $months[$cursor->format('Y-m')] = ['month' => $cursor->format('Y-m'), 'new' => 0, 'expansion' => 0, 'contraction' => 0, 'churn' => 0, 'reactivation' => 0, 'net_new' => 0, 'mrr' => 0];
            $cursor = $cursor->addMonthNoOverflow();
        }

        if ($months === []) {
            return [];
        }

        $level = 0;
        $levels = [];

        $this->replay($currency, 0, [], function (int $at, int $before, int $after, bool $first) use (&$months, &$level, &$levels): void {
            $key = CarbonImmutable::createFromTimestampUTC($at)->format('Y-m');
            $level += $after - $before;
            $levels[$key] = $level;

            if (! isset($months[$key])) {
                return;
            }

            $kind = match (true) {
                $before === 0 => $first ? 'new' : 'reactivation',
                $after === 0 => 'churn',
                $after > $before => 'expansion',
                default => 'contraction',
            };

            $months[$key][$kind] += abs($after - $before);
        });

        ksort($levels);
        $carry = 0;

        foreach ($levels as $key => $value) {
            if ($key < array_key_first($months)) {
                $carry = $value;
            }
        }

        foreach ($months as $key => $row) {
            $carry = $levels[$key] ?? $carry;
            $months[$key]['mrr'] = $carry;
            $months[$key]['net_new'] = $row['new'] + $row['expansion'] + $row['reactivation'] - $row['contraction'] - $row['churn'];
        }

        return array_values($months);
    }

    /**
     * Streams the events once, oldest first. Instead of keeping every subscription's history, the running total
     * is sampled at each of $trendEnds (ascending unix timestamps), so memory stays proportional to subscriptions.
     *
     * @param  list<int>  $trendEnds
     * @param  (callable(int, int, int, bool): void)|null  $onChange  (event time, customer MRR before, after, first time positive) for each change
     * @return array{trend: list<int>, new: int, reactivated: int, churned: int, start_active: int}
     */
    private function replay(string $currency, int $windowStart, array $trendEnds, ?callable $onChange = null, ?int $until = null): array
    {
        $trend = [];
        $total = 0;
        $subscriptionMrr = [];
        $customerMrr = [];
        $everPositive = [];
        $positive = 0;
        $startActive = null;
        $counts = ['new' => 0, 'reactivated' => 0, 'churned' => 0];

        // A customer-level discount starting or ending changes the MRR of that customer's subscriptions without any
        // subscription event, so their latest snapshots are kept and re-valued at each such moment.
        $this->customerDiscountRows = Discount::withTrashed()->customerLevel()->with('coupon')->get()->groupBy('customer_id')->all();
        $boundaries = $this->customerDiscountBoundaries($until ?? CarbonImmutable::now()->getTimestamp());
        $next = 0;
        $snapshots = [];

        $advance = function (int $at) use (&$trend, &$total, &$startActive, &$positive, $trendEnds, $windowStart): void {
            $startActive ??= $at >= $windowStart ? $positive : null;

            while (count($trend) < count($trendEnds) && $at > $trendEnds[count($trend)]) {
                $trend[] = $total;
            }
        };

        $apply = function (string $subscriptionId, string $customerId, int $mrr, int $at) use (&$total, &$subscriptionMrr, &$customerMrr, &$everPositive, &$positive, &$counts, $onChange, $windowStart): void {
            $before = $customerMrr[$customerId] ?? 0;
            $after = $before - ($subscriptionMrr[$subscriptionId] ?? 0) + $mrr;

            $total += $mrr - ($subscriptionMrr[$subscriptionId] ?? 0);
            $subscriptionMrr[$subscriptionId] = $mrr;
            $customerMrr[$customerId] = $after;

            if ($onChange !== null && $before !== $after) {
                $onChange($at, max(0, $before), max(0, $after), ! isset($everPositive[$customerId]));
            }

            if ($before <= 0 && $after > 0) {
                $positive++;
                $at >= $windowStart && $counts[isset($everPositive[$customerId]) ? 'reactivated' : 'new']++;
                $everPositive[$customerId] = true;
            } elseif ($before > 0 && $after <= 0) {
                $positive--;
                $at >= $windowStart && $counts['churned']++;
            }
        };

        $boundariesUpTo = function (int $at) use (&$next, &$snapshots, $boundaries, $advance, $apply): void {
            while ($next < count($boundaries) && $boundaries[$next][0] <= $at) {
                [$moment, $customerId] = $boundaries[$next++];
                $advance($moment);

                foreach ($snapshots[$customerId] ?? [] as $subscriptionId => $snapshot) {
                    $apply((string) $subscriptionId, $customerId, $this->snapshotMrr($snapshot, $moment), $moment);
                }
            }
        };

        foreach ($this->subscriptionEvents() as $event) {
            $snapshot = $event->data;

            if (strtolower((string) ($snapshot['currency'] ?? '')) !== $currency || ! is_string($snapshot['customer'] ?? null)) {
                continue;
            }

            $at = $event->created_at->getTimestamp();
            $boundariesUpTo($at);
            $advance($at);

            $subscriptionId = (string) $snapshot['id'];
            $customerId = $snapshot['customer'];

            if (isset($this->customerDiscountRows[$customerId])) {
                $snapshots[$customerId][$subscriptionId] = array_intersect_key($snapshot, array_flip(['customer', 'status', 'currency', 'items', 'discounts', 'discount']));
            }

            $apply($subscriptionId, $customerId, $this->snapshotMrr($snapshot, $at), $at);
        }

        $boundariesUpTo(PHP_INT_MAX);

        while (count($trend) < count($trendEnds)) {
            $trend[] = $total;
        }

        return ['trend' => $trend, 'start_active' => $startActive ?? $positive] + $counts;
    }

    /** @return list<array{0: int, 1: string}> moments (up to $until) a customer-level discount started or ended, oldest first */
    private function customerDiscountBoundaries(int $until): array
    {
        $boundaries = [];

        foreach ($this->customerDiscountRows as $customerId => $discounts) {
            foreach ($discounts as $discount) {
                foreach ([$discount->start, $this->endOf($discount)] as $moment) {
                    if ($moment !== null && $moment->getTimestamp() <= $until) {
                        $boundaries[$moment->getTimestamp().'|'.$customerId] = [$moment->getTimestamp(), (string) $customerId];
                    }
                }
            }
        }

        usort($boundaries, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $boundaries;
    }

    /** When a discount stopped applying: its scheduled end or its removal, whichever came first. */
    private function endOf(Discount $discount): ?CarbonImmutable
    {
        $deleted = $discount->deleted_at ? CarbonImmutable::make($discount->deleted_at) : null;

        return $discount->end && $deleted ? $discount->end->min($deleted) : ($discount->end ?? $deleted);
    }

    private function activeAt(Discount $discount, int $at): bool
    {
        $end = $this->endOf($discount);

        return $discount->start !== null && $discount->start->getTimestamp() <= $at && ($end === null || $end->getTimestamp() > $at);
    }

    /**
     * Subscription events oldest first, in keyset pages: a buffered cursor() would hold every snapshot in memory.
     *
     * @return \Generator<int, Event>
     */
    private function subscriptionEvents(): \Generator
    {
        $after = null;

        do {
            $page = Event::query()
                ->whereIn('type', self::SUBSCRIPTION_EVENTS)
                ->when($after, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->where('created_at', '>', $after->created_at)
                    ->orWhere(fn (Builder $query) => $query->where('created_at', $after->created_at)->where('id', '>', $after->id))))
                ->orderBy('created_at')->orderBy('id')
                ->limit(1000)
                ->get(['id', 'type', 'data', 'created_at']);

            yield from $page;

            $after = $page->last();
        } while ($page->count() === 1000);
    }

    /** @return list<int> end of each of the earlier trend months, oldest first */
    private function trendEnds(CarbonImmutable $now): array
    {
        $ends = [];

        for ($i = self::MONTHS - 1; $i > 0; $i--) {
            $ends[] = $now->startOfMonth()->subMonthsNoOverflow($i)->endOfMonth()->getTimestamp();
        }

        return $ends;
    }

    /**
     * @param  list<int>  $monthTotals  replay() totals at trendEnds(), oldest first
     * @return list<array{month: string, label: string, mrr: int}>
     */
    private function trend(array $monthTotals, int $currentMrr, CarbonImmutable $now): array
    {
        $points = [];

        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $month = $now->startOfMonth()->subMonthsNoOverflow($i);
            $mrr = $i > 0 ? $monthTotals[self::MONTHS - 1 - $i] : $currentMrr;

            $points[] = ['month' => $month->format('Y-m'), 'label' => $month->format('M Y'), 'mrr' => $mrr];
        }

        return $points;
    }

    /** @param  array<string, mixed>  $snapshot  a subscription as stored in an event */
    private function snapshotMrr(array $snapshot, int $at): int
    {
        if (! in_array(SubscriptionStatus::tryFrom((string) ($snapshot['status'] ?? '')), self::COUNTED, true)) {
            return 0;
        }

        $lines = [];
        $currency = strtolower((string) $snapshot['currency']);

        foreach ($snapshot['items']['data'] ?? [] as $item) {
            $price = $this->price((string) ($item['price']['id'] ?? ''));
            $line = $price ? $this->itemLine($this->line($price, $item['quantity'] ?? null, $currency), $this->specs($this->snapshotDiscounts($item['discounts'] ?? [], $at)), $currency) : null;
            $line && $lines[] = $line;
        }

        $own = $this->snapshotDiscounts($snapshot['discounts'] ?? (isset($snapshot['discount']) ? [$snapshot['discount']] : []), $at);

        // As on invoices: the subscription's own running discounts win, otherwise the customer's apply, oldest first.
        $discounts = $own->isNotEmpty() ? $own : collect($this->customerDiscountRows[$snapshot['customer'] ?? ''] ?? [])
            ->filter(fn (Discount $discount) => $this->activeAt($discount, $at));

        return $this->mrrFrom($lines, $this->specs($discounts), $currency);
    }

    /**
     * Discounts a snapshot lists (ids or expanded objects) still running at $at, read from their rows so stacking and
     * applies_to count.
     *
     * @param  list<string|array<string, mixed>>  $ids
     * @return Collection<int, Discount>
     */
    private function snapshotDiscounts(array $ids, int $at): Collection
    {
        $ids = array_values(array_filter(array_map(fn ($id) => is_array($id) ? ($id['id'] ?? null) : $id, $ids), 'is_string'));
        $missing = array_diff($ids, array_keys($this->discountRows));

        if ($missing !== []) {
            $this->discountRows += Discount::withTrashed()->with('coupon')->whereIn('id', $missing)->get()->keyBy('id')->all()
                + array_fill_keys($missing, null);
        }

        return collect($ids)->map(fn (string $id) => $this->discountRows[$id])
            ->filter(fn (?Discount $discount) => $discount && (($end = $this->endOf($discount)) === null || $end->getTimestamp() > $at))->values();
    }

    private function price(string $id): ?Price
    {
        return $this->prices[$id] ??= Price::query()->find($id);
    }

    /** @return array{amount: string, product: ?string, interval: RecurringInterval, count: int}|null */
    private function line(Price $price, ?int $quantity, ?string $currency = null): ?array
    {
        if (! $price->isRecurring() || $price->isMetered() || $quantity === null) {
            return null;
        }

        $amount = $price->amountForQuantity($quantity, $currency);

        return $amount > 0
            ? ['amount' => $this->monthly((string) $amount, $price->recurring_interval, $price->recurring_interval_count), 'product' => $price->product_id, 'interval' => $price->recurring_interval, 'count' => $price->recurring_interval_count]
            : null;
    }

    private function monthly(string $amount, RecurringInterval $interval, int $count): string
    {
        $count = max(1, $count);
        $factor = match ($interval) {
            RecurringInterval::Day => '365',
            RecurringInterval::Week => '52',
            RecurringInterval::Month => '12',
            RecurringInterval::Year => '1',
        };

        return bcdiv(bcmul($amount, $factor, self::SCALE), bcmul('12', (string) $count, self::SCALE), self::SCALE);
    }

    /** @return array{percent: ?float, amount: ?int, currency: ?string, products: list<string>}|null */
    private function spec(?Coupon $coupon): ?array
    {
        return $coupon === null || $coupon->duration === CouponDuration::Once
            ? null
            : ['percent' => $coupon->percent_off, 'amount' => $coupon->amount_off, 'currency' => $coupon->currency, 'products' => $coupon->applies_to_products ?? []];
    }

    /**
     * @param  list<array{amount: string, product: ?string, interval: RecurringInterval, count: int}>  $lines
     * @param  list<array{percent: ?float, amount: ?int, currency: ?string, products: list<string>}>  $discounts
     */
    private function mrrFrom(array $lines, array $discounts, string $currency): int
    {
        $total = '0';

        foreach ($this->discounted($lines, $discounts, $currency) as $line) {
            $total = bcadd($total, $line['amount'], self::SCALE);
        }

        return PriceCalculator::round($total);
    }

    /**
     * @param  list<array{amount: string, product: ?string, interval: RecurringInterval, count: int}>  $lines
     * @param  list<array{percent: ?float, amount: ?int, currency: ?string, products: list<string>}>  $discounts
     * @return list<array{amount: string, product: ?string, interval: RecurringInterval, count: int}>
     */
    private function discounted(array $lines, array $discounts, string $currency): array
    {
        if ($lines === []) {
            return [];
        }

        foreach ($discounts as $discount) {
            $eligible = array_keys(array_filter($lines, fn (array $line) => $discount['products'] === []
                || in_array($line['product'], $discount['products'], true)));

            if ($discount['percent'] !== null) {
                $keep = bcdiv(bcsub('100', number_format((float) $discount['percent'], 4, '.', ''), 4), '100', self::SCALE);

                foreach ($eligible as $key) {
                    $lines[$key]['amount'] = bcmul($lines[$key]['amount'], $keep, self::SCALE);
                }
            } elseif ($discount['amount'] !== null && strtolower((string) $discount['currency']) === strtolower($currency)) {
                $off = $this->monthly((string) $discount['amount'], $lines[0]['interval'], $lines[0]['count']);

                foreach ($eligible as $key) {
                    $take = bccomp($lines[$key]['amount'], $off, self::SCALE) < 0 ? $lines[$key]['amount'] : $off;
                    $lines[$key]['amount'] = bcsub($lines[$key]['amount'], $take, self::SCALE);
                    $off = bcsub($off, $take, self::SCALE);
                }
            }
        }

        return $lines;
    }
}
