<?php

namespace App\Billing\Services;

use App\Billing\Enums\CouponDuration;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\QuoteTerms;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\PromotionCode;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Redeeming coupons / promotion codes into Discounts, allocating discounts over invoice lines and
 * ending discounts (consumed, expired, deleted).
 */
class DiscountService
{
    public function __construct(private readonly EventRecorder $events) {}

    /** Exactly one of a coupon id or a promotion code id, as sent by clients. */
    public function resolve(?string $coupon, ?string $promotionCode): Coupon|PromotionCode
    {
        if (($coupon === null || $coupon === '') === ($promotionCode === null || $promotionCode === '')) {
            throw BillingException::invalid('Specify exactly one of coupon and promotion_code.', 'coupon');
        }

        if ($promotionCode) {
            return PromotionCode::query()->with('coupon')->find($promotionCode)
                ?? throw BillingException::noSuch("No such promotion code: ':id'", 'promotion_code', replace: ['id' => $promotionCode]);
        }

        return Coupon::findPublic($coupon, QuoteTerms::active())
            ?? throw BillingException::noSuch("No such coupon: ':id'", 'coupon', replace: ['id' => $coupon]);
    }

    /**
     * Creates the discount for $source on a target and bumps the redemption counters atomically.
     * Target: a subscription, or $context subscription_item_id / invoice_id / invoice_item_id, else the customer.
     *
     * @param  array{currency?: string, first_invoice_subtotal?: int, excluding_subscription_id?: string,
     *               subscription_item_id?: string, invoice_id?: string, invoice_item_id?: string,
     *               start?: \DateTimeInterface}  $context
     */
    public function redeem(Coupon|PromotionCode $source, Customer $customer, ?Subscription $subscription = null, array $context = []): Discount
    {
        return DB::transaction(function () use ($source, $customer, $subscription, $context): Discount {
            $code = $source instanceof PromotionCode ? $source : null;
            $coupon = $code ? $code->coupon : $source;

            $this->assertRedeemable($coupon, $code, $customer, $subscription, $context);
            $this->bumpCounters($coupon, $code);

            $start = CarbonImmutable::make($context['start'] ?? now());
            $attributes = [
                'coupon_id' => $coupon->id,
                'promotion_code_id' => $code?->id,
                'customer_id' => $customer->id,
                'subscription_id' => $subscription?->id,
                'subscription_item_id' => $context['subscription_item_id'] ?? null,
                'invoice_id' => $context['invoice_id'] ?? null,
                'invoice_item_id' => $context['invoice_item_id'] ?? null,
                'start' => $start,
                'end' => $coupon->duration === CouponDuration::Repeating ? $start->addMonthsNoOverflow($coupon->duration_in_months) : null,
            ];

            $replaced = null;

            if ($subscription === null && ! array_filter([$attributes['subscription_item_id'], $attributes['invoice_id'], $attributes['invoice_item_id']])) {
                $replaced = Discount::query()->customerLevel()->where('customer_id', $customer->id)->with('coupon')->first();
                $replaced?->delete();
            }

            $discount = Discount::create($attributes)->load('coupon');

            if ($discount->isOwnerLevel()) {
                $replaced
                    ? $this->events->record('customer.discount.updated', $discount, ['source' => ['type' => 'coupon', 'coupon' => $replaced->coupon->public_id], 'promotion_code' => $replaced->promotion_code_id])
                    : $this->events->record('customer.discount.created', $discount);
            }

            return $discount;
        });
    }

    /** Ends a discount: explicit delete, once-consumption, expiry or owner cancellation. Never refunds anything. */
    public function end(Discount $discount): Discount
    {
        if ($discount->trashed()) {
            return $discount;
        }

        $discount->loadMissing('coupon');

        DB::transaction(function () use ($discount): void {
            $discount->delete();

            if ($discount->isOwnerLevel()) {
                $this->events->record('customer.discount.deleted', $discount);
            }
        });

        return $discount;
    }

    public function removeCustomerDiscount(Customer $customer): Discount
    {
        $discount = Discount::query()->customerLevel()->where('customer_id', $customer->id)->first()
            ?? throw BillingException::missing('No active discount for this customer.');

        return $this->end($discount);
    }

    /** @return Collection<int, Discount> the removed subscription-level discounts */
    public function removeSubscriptionDiscounts(Subscription $subscription): Collection
    {
        $discounts = Discount::query()->subscriptionLevel()->where('subscription_id', $subscription->id)->oldest('start')->get();

        if ($discounts->isEmpty()) {
            throw BillingException::missing('No active discount for this subscription.');
        }

        DB::transaction(function () use ($discounts, $subscription): void {
            $discounts->each(fn (Discount $discount) => $this->end($discount));
            $this->events->record('customer.subscription.updated', $subscription, ['discounts' => $discounts->pluck('id')->all()]);
        });

        return $discounts;
    }

    /** Subscription cancelled: its subscription- and item-level discounts stop (finalized invoices keep referencing them). */
    public function endForSubscription(Subscription $subscription): void
    {
        Discount::query()->where('subscription_id', $subscription->id)->get()->each(fn (Discount $d) => $this->end($d));
    }

    /** Sweep for the engine, run inside a billing context: ends discounts whose window has passed. */
    public function endExpired(): int
    {
        $expired = Discount::query()->whereNotNull('end')->where('end', '<=', now())->get();
        $expired->each(fn (Discount $d) => $this->end($d));

        return $expired->count();
    }

    /**
     * Per-line discount amounts for one discount. Lines are `amount`, `product_id`, `discountable`;
     * `amount` must already be net of previously applied discounts (discount order matters).
     * Credits (<= 0) and non-discountable lines are skipped; the result keeps the keys of $lines.
     *
     * @param  array<int|string, array{amount: int, product_id?: ?string, discountable?: bool}>  $lines
     * @return array<int|string, int>
     */
    public function allocate(array $lines, Discount $discount, string $currency): array
    {
        $coupon = $discount->coupon;
        $result = array_fill_keys(array_keys($lines), 0);
        $eligible = [];

        foreach ($lines as $key => $line) {
            $amount = (int) ($line['amount'] ?? 0);

            if ($amount > 0 && ($line['discountable'] ?? true) && $coupon->appliesToProduct($line['product_id'] ?? null)) {
                $eligible[$key] = $amount;
            }
        }

        if (! $eligible) {
            return $result;
        }

        if ($coupon->percent_off !== null) {
            $basisPoints = (int) round($coupon->percent_off * 100);

            foreach ($eligible as $key => $amount) {
                $result[$key] = min($amount, (int) bcdiv(bcadd(bcmul((string) $amount, (string) $basisPoints), '5000'), '10000', 0));
            }

            return $result;
        }

        if (strcasecmp((string) $coupon->currency, $currency) !== 0) {
            return $result;
        }

        $pool = array_sum($eligible);
        $total = min((int) $coupon->amount_off, $pool);
        $fractions = [];

        foreach ($eligible as $key => $amount) {
            // bcmath: amount_off * line can exceed PHP_INT_MAX in high-denomination currencies.
            $product = bcmul((string) $total, (string) $amount);
            $result[$key] = (int) bcdiv($product, (string) $pool, 0);
            $fractions[$key] = (int) bcmod($product, (string) $pool);
        }

        // Leftover units go to the largest fractional remainders; usort is stable so ties favour earlier lines.
        $order = array_keys($fractions);
        usort($order, fn ($a, $b) => $fractions[$b] <=> $fractions[$a]);

        for ($left = $total - array_sum($result), $i = 0; $left > 0; $left--, $i++) {
            $result[$order[$i]]++;
        }

        return $result;
    }

    /**
     * Applies ordered discounts one after another, each on what the previous ones left.
     *
     * @param  array<int|string, array{amount: int, product_id?: ?string, discountable?: bool}>  $lines
     * @param  iterable<Discount>  $discounts
     * @return array{lines: array<int|string, list<array{discount: string, amount: int}>>, totals: array<string, int>}
     */
    public function allocateAll(array $lines, iterable $discounts, string $currency): array
    {
        $perLine = array_fill_keys(array_keys($lines), []);
        $totals = [];

        foreach ($discounts as $discount) {
            foreach ($this->allocate($lines, $discount, $currency) as $key => $amount) {
                if ($amount <= 0) {
                    continue;
                }

                $lines[$key]['amount'] -= $amount;
                $perLine[$key][] = ['discount' => $discount->id, 'amount' => $amount];
                $totals[$discount->id] = ($totals[$discount->id] ?? 0) + $amount;
            }
        }

        return ['lines' => $perLine, 'totals' => $totals];
    }

    /** @param  array<string, mixed>  $context */
    private function assertRedeemable(Coupon $coupon, ?PromotionCode $code, Customer $customer, ?Subscription $subscription, array $context): void
    {
        // A quote being accepted keeps the discount it locked even if the coupon was deleted, expired or deactivated since.
        $locked = QuoteTerms::active();

        if ($coupon->trashed() && ! $locked) {
            throw BillingException::noSuch("No such coupon: ':id'", 'coupon', replace: ['id' => $coupon->public_id]);
        }

        if ($coupon->isExpired() && ! $locked) {
            throw $this->fail('coupon_expired', "Coupon ':id' has expired.", 'coupon', ['id' => $coupon->public_id]);
        }

        if ($coupon->isExhausted()) {
            throw $this->fail('coupon_redemption_limit', "Coupon ':id' has reached its maximum number of redemptions.", 'coupon', ['id' => $coupon->public_id]);
        }

        $currency = $context['currency'] ?? $subscription?->currency ?? $customer->currency;

        if ($coupon->amount_off !== null && $currency && strcasecmp($coupon->currency, $currency) !== 0) {
            throw $this->fail('coupon_currency_mismatch', "Coupon ':id' is in :couponCurrency, not :currency.", 'coupon', ['id' => $coupon->public_id, 'couponCurrency' => $coupon->currency, 'currency' => $currency]);
        }

        if (! $code) {
            return;
        }

        if ((! $locked && (! $code->active_flag || $code->isExpired())) || $code->isExhausted()) {
            throw $this->fail('promotion_code_inactive', "Promotion code ':code' is not active.", 'promotion_code', ['code' => $code->code]);
        }

        if ($code->customer_id !== null && $code->customer_id !== $customer->id) {
            throw $this->fail('promotion_code_customer_mismatch', "Promotion code ':code' is not available for this customer.", 'promotion_code', ['code' => $code->code]);
        }

        $onItem = ! empty($context['subscription_item_id']) || ! empty($context['invoice_item_id']);

        if ($onItem && ($code->minimum_amount !== null || $code->customer_id !== null)) {
            throw $this->fail('promotion_code_not_allowed', 'Promotion codes with a customer or minimum amount restriction cannot be applied to items.', 'promotion_code');
        }

        if ($code->first_time_transaction) {
            $excluding = $context['excluding_subscription_id'] ?? $subscription?->id;

            $hasHistory = Invoice::query()->where('customer_id', $customer->id)->where('status', '!=', 'draft')->exists()
                || Subscription::query()->where('customer_id', $customer->id)->when($excluding, fn ($q) => $q->whereKeyNot($excluding))->exists();

            if ($hasHistory) {
                throw $this->fail('promotion_code_first_time_only', "Promotion code ':code' is only valid for a customer's first purchase.", 'promotion_code', ['code' => $code->code]);
            }
        }

        if ($code->minimum_amount !== null) {
            $subtotal = $context['first_invoice_subtotal'] ?? null;

            if ($subtotal === null || $subtotal < $code->minimum_amount || strcasecmp((string) $currency, (string) $code->minimum_amount_currency) !== 0) {
                throw $this->fail('promotion_code_minimum_amount', "Promotion code ':code' requires a minimum of :amount :currency.", 'promotion_code', ['code' => $code->code, 'amount' => $code->minimum_amount, 'currency' => $code->minimum_amount_currency]);
            }
        }
    }

    /** Conditional UPDATEs keep concurrent redemptions at the cap; any failure rolls back the surrounding transaction. */
    private function bumpCounters(Coupon $coupon, ?PromotionCode $code): void
    {
        $hasRoom = fn ($q) => $q->whereNull('max_redemptions')->orWhereColumn('times_redeemed', '<', 'max_redemptions');

        if (! Coupon::query()->withTrashed()->whereKey($coupon->id)->where($hasRoom)->increment('times_redeemed')) {
            throw $this->fail('coupon_redemption_limit', "Coupon ':id' has reached its maximum number of redemptions.", 'coupon', ['id' => $coupon->public_id]);
        }

        $coupon->setAttribute('times_redeemed', $coupon->times_redeemed + 1)->syncOriginalAttribute('times_redeemed');

        if (! $code) {
            return;
        }

        if (! PromotionCode::query()->whereKey($code->id)->when(! QuoteTerms::active(), fn ($q) => $q->where('active_flag', true))->where($hasRoom)->increment('times_redeemed')) {
            throw $this->fail('promotion_code_inactive', "Promotion code ':code' is not active.", 'promotion_code', ['code' => $code->code]);
        }

        $code->setAttribute('times_redeemed', $code->times_redeemed + 1)->syncOriginalAttribute('times_redeemed');
    }

    /** @param  array<string, scalar|null>  $replace */
    private function fail(string $code, string $message, string $param, array $replace = []): BillingException
    {
        return new BillingException($message, param: $param, errorCode: $code, replace: $replace);
    }
}
