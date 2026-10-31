<?php

namespace Tests\Feature\Discounts;

use App\Billing\Enums\CouponDuration;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\DiscountService;
use App\Models\Coupon;
use App\Models\Discount;
use App\Models\Event;
use App\Models\PromotionCode;
use Tests\TestCase;

class DiscountsTest extends TestCase
{
    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::create($attributes + ['percent_off' => 20, 'duration' => CouponDuration::Once]);
    }

    private function service(): DiscountService
    {
        return app(DiscountService::class);
    }

    private function code(Coupon $coupon, array $attributes = []): PromotionCode
    {
        return PromotionCode::create($attributes + ['coupon_id' => $coupon->id, 'code' => 'SPRING25']);
    }

    private function redeemError(callable $fn): string
    {
        try {
            $fn();
        } catch (BillingException $e) {
            return (string) $e->errorCode;
        }

        return 'none';
    }

    public function test_coupon_crud_and_events(): void
    {
        $headers = $this->apiHeaders();
        $product = $this->makeProduct();

        $this->postJson('/v1/coupons', [
            'id' => 'SAVE20', 'name' => 'Save', 'percent_off' => 20, 'duration' => 'repeating', 'duration_in_months' => 3,
            'applies_to' => ['products' => [$product->id]], 'metadata' => ['k' => 'v'],
        ], $headers)->assertOk()
            ->assertJsonPath('id', 'SAVE20')
            ->assertJsonPath('object', 'coupon')
            ->assertJsonPath('valid', true)
            ->assertJsonMissingPath('applies_to');

        $this->getJson('/v1/coupons/SAVE20?expand[]=applies_to', $headers)->assertJsonPath('applies_to.products.0', $product->id);

        $this->postJson('/v1/coupons/SAVE20', ['name' => 'Renamed', 'metadata' => ['k2' => 'v2']], $headers)
            ->assertOk()->assertJsonPath('name', 'Renamed')->assertJsonPath('metadata.k', 'v')->assertJsonPath('metadata.k2', 'v2');
        $this->postJson('/v1/coupons/SAVE20', ['percent_off' => 50], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->postJson('/v1/coupons', ['id' => 'SAVE20', 'percent_off' => 5], $headers)->assertStatus(409)->assertJsonPath('error.code', 'resource_already_exists');
        $this->postJson('/v1/coupons', ['percent_off' => 5, 'amount_off' => 5, 'currency' => 'usd'], $headers)->assertStatus(400);
        $this->postJson('/v1/coupons', ['percent_off' => 5, 'duration' => 'repeating'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'duration_in_months');
        $this->postJson('/v1/coupons', ['amount_off' => 500], $headers)->assertStatus(400)->assertJsonPath('error.param', 'currency');

        $this->deleteJson('/v1/coupons/SAVE20', [], $headers)->assertOk()->assertExactJson(['id' => 'SAVE20', 'object' => 'coupon', 'deleted' => true]);
        $this->getJson('/v1/coupons/SAVE20', $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->postJson('/v1/coupons/SAVE20', ['name' => 'x'], $headers)->assertNotFound();
        $this->getJson('/v1/coupons', $headers)->assertJsonCount(0, 'data');

        $this->assertSame(
            ['coupon.created', 'coupon.updated', 'coupon.deleted'],
            Event::query()->orderBy('id')->pluck('type')->all(),
        );

    }

    public function test_coupon_ids_are_isolated_per_account_and_mode(): void
    {
        $other = $this->createAccount();

        $this->postJson('/v1/coupons', ['id' => 'SAME', 'percent_off' => 10], $this->apiHeaders())->assertOk();
        $this->postJson('/v1/coupons', ['id' => 'SAME', 'percent_off' => 10], $this->apiHeaders(true))->assertOk();
        $this->postJson('/v1/coupons', ['id' => 'SAME', 'percent_off' => 10], $this->apiHeaders(account: $other))->assertOk();

        $this->getJson('/v1/coupons/SAME', $this->apiHeaders(account: $other))->assertOk();
        $this->postJson('/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => 'NOPE']], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
    }

    public function test_promotion_code_creation_uniqueness_and_activation_rules(): void
    {
        $headers = $this->apiHeaders();
        $coupon = $this->coupon(['public_id' => 'C1', 'max_redemptions' => 1]);
        $customer = $this->makeCustomer();

        $first = $this->postJson('/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => 'C1'], 'code' => 'Spring-25'], $headers)
            ->assertOk()->assertJsonPath('active', true)->assertJsonPath('promotion.coupon', 'C1')->assertJsonPath('coupon.id', 'C1');

        $this->postJson('/v1/promotion_codes', ['coupon' => 'C1', 'code' => 'SPRING-25'], $headers)->assertStatus(400);
        $this->postJson('/v1/promotion_codes', ['coupon' => 'C1', 'code' => 'SPRING-25', 'customer' => $customer->id], $headers)->assertOk();
        $this->postJson('/v1/promotion_codes', ['coupon' => 'C1', 'max_redemptions' => 2], $headers)->assertStatus(400);

        $generated = $this->postJson('/v1/promotion_codes', ['coupon' => 'C1'], $headers)->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $generated);

        $id = $first->json('id');
        $this->postJson("/v1/promotion_codes/{$id}", ['active' => false], $headers)->assertOk()->assertJsonPath('active', false);
        $this->postJson('/v1/promotion_codes', ['coupon' => 'C1', 'code' => 'spring-25'], $headers)->assertOk();
        $this->postJson("/v1/promotion_codes/{$id}", ['active' => true], $headers)->assertStatus(400);
        $this->postJson("/v1/promotion_codes/{$id}", ['code' => 'X'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->assertCount(2, $this->getJson('/v1/promotion_codes?code=SPRING-25&active=true', $headers)->json('data'));

        $this->service()->redeem($coupon, $customer);
        $this->getJson('/v1/promotion_codes?active=true', $headers)->assertJsonCount(0, 'data');
        $this->getJson("/v1/promotion_codes/{$id}?expand[]=promotion.coupon", $headers)->assertJsonPath('promotion.coupon.times_redeemed', 1);
    }

    public function test_redeem_enforces_limits_and_restrictions(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer(['email' => 'b@example.com']);

        $capped = $this->coupon(['max_redemptions' => 2]);
        $this->service()->redeem($capped, $customer);
        $this->service()->redeem($capped, $other);
        $this->assertSame('coupon_redemption_limit', $this->redeemError(fn () => $this->service()->redeem($capped, $customer)));
        $this->assertSame(2, $capped->fresh()->times_redeemed);
        $this->assertSame(2, Discount::query()->count());

        $coupon = $this->coupon();
        $locked = $this->code($coupon, ['customer_id' => $customer->id, 'code' => 'VIP']);
        $this->assertSame('promotion_code_customer_mismatch', $this->redeemError(fn () => $this->service()->redeem($locked, $other)));
        $this->assertSame(0, $coupon->fresh()->times_redeemed);

        $firstTime = $this->code($coupon, ['code' => 'FIRST', 'first_time_transaction' => true]);
        $this->makeSubscription($customer);
        $this->assertSame('promotion_code_first_time_only', $this->redeemError(fn () => $this->service()->redeem($firstTime, $customer)));
        $this->service()->redeem($firstTime, $this->makeCustomer(['email' => 'new@example.com']));

        $minimum = $this->code($coupon, ['code' => 'BIG', 'minimum_amount' => 5000, 'minimum_amount_currency' => 'usd']);
        $this->assertSame('promotion_code_minimum_amount', $this->redeemError(fn () => $this->service()->redeem($minimum, $other, null, ['currency' => 'usd', 'first_invoice_subtotal' => 4999])));
        $this->assertSame('promotion_code_minimum_amount', $this->redeemError(fn () => $this->service()->redeem($minimum, $other, null, ['currency' => 'eur', 'first_invoice_subtotal' => 9000])));
        $this->service()->redeem($minimum, $other, null, ['currency' => 'usd', 'first_invoice_subtotal' => 5000]);

        $expiring = $this->code($coupon, ['code' => 'SOON', 'expires_at' => now()->addDay()]);
        $this->travel(2)->days();
        $this->assertSame('promotion_code_inactive', $this->redeemError(fn () => $this->service()->redeem($expiring, $other)));

        $money = $this->coupon(['percent_off' => null, 'amount_off' => 500, 'currency' => 'usd']);
        $this->assertSame('coupon_currency_mismatch', $this->redeemError(fn () => $this->service()->redeem($money, $other, null, ['currency' => 'eur'])));
    }

    public function test_customer_discount_replacement_events_and_delete_endpoints(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $first = $this->coupon(['public_id' => 'A']);
        $second = $this->coupon(['public_id' => 'B', 'duration' => CouponDuration::Forever]);

        $this->service()->redeem($first, $customer);
        $replacement = $this->service()->redeem($second, $customer);

        $this->assertSame(1, Discount::query()->customerLevel()->count());
        $this->assertSame(['customer.discount.created', 'customer.discount.updated'], Event::query()->orderBy('id')->pluck('type')->all());

        $this->deleteJson("/v1/customers/{$customer->id}/discount", [], $headers)->assertOk()
            ->assertExactJson(['id' => $replacement->id, 'object' => 'discount', 'deleted' => true]);
        $this->deleteJson("/v1/customers/{$customer->id}/discount", [], $headers)->assertNotFound();
        $this->assertSame(2, $second->fresh()->times_redeemed + $first->fresh()->times_redeemed);

        $subscription = $this->makeSubscription($customer);
        $this->service()->redeem($first, $customer, $subscription);
        $this->deleteJson("/v1/subscriptions/{$subscription->id}/discount", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->assertContains('customer.subscription.updated', Event::query()->pluck('type')->all());
        $this->deleteJson("/v1/subscriptions/{$subscription->id}/discount", [], $headers)->assertNotFound();
    }

    public function test_repeating_discount_window_and_once_consumption(): void
    {
        $this->freezeTime();
        $customer = $this->makeCustomer();
        $repeating = $this->coupon(['duration' => CouponDuration::Repeating, 'duration_in_months' => 2]);
        $discount = $this->service()->redeem($repeating, $customer);

        $this->assertSame(now()->addMonthsNoOverflow(2)->getTimestamp(), $discount->end->getTimestamp());
        $this->assertSame(0, $this->service()->endExpired());

        $this->travel(3)->months();
        $this->assertSame(1, $this->service()->endExpired());
        $this->assertSame(0, Discount::query()->count());
        $this->assertNotNull(Discount::withTrashed()->find($discount->id)->coupon);

        $once = $this->service()->redeem($this->coupon(), $customer);
        $this->service()->end($once);
        $this->assertSame(0, Discount::query()->count());
    }

    public function test_allocation_percent_amount_scope_and_order(): void
    {
        $service = $this->service();
        $product = $this->makeProduct();
        $other = $this->makeProduct();
        $customer = $this->makeCustomer();

        $lines = [
            ['amount' => 1005, 'product_id' => $product->id],
            ['amount' => 333, 'product_id' => $other->id],
            ['amount' => 1000, 'product_id' => $product->id, 'discountable' => false],
            ['amount' => -200, 'product_id' => $product->id],
        ];

        $percent = $service->redeem($this->coupon(['percent_off' => 12.5, 'duration' => CouponDuration::Forever]), $customer);
        $this->assertSame([126, 42, 0, 0], $service->allocate($lines, $percent, 'usd'));

        $amount = $service->redeem($this->coupon(['percent_off' => null, 'amount_off' => 101, 'currency' => 'usd']), $customer);
        $split = $service->allocate($lines, $amount, 'usd');
        $this->assertSame(101, array_sum($split));
        $this->assertSame([0, 0], [$split[2], $split[3]]);
        $this->assertSame(0, array_sum($service->allocate($lines, $amount, 'eur')));

        $scoped = $service->redeem($this->coupon(['percent_off' => 100, 'applies_to_products' => [$other->id]]), $customer);
        $this->assertSame([0, 333, 0, 0], $service->allocate($lines, $scoped, 'usd'));

        $five = $service->redeem($this->coupon(['percent_off' => null, 'amount_off' => 500, 'currency' => 'usd']), $customer);
        $twenty = $service->redeem($this->coupon(['percent_off' => 20]), $customer);
        $single = [['amount' => 10000]];

        $percentFirst = $service->allocateAll($single, [$twenty, $five], 'usd');
        $amountFirst = $service->allocateAll($single, [$five, $twenty], 'usd');
        $this->assertSame(2000 + 500, array_sum($percentFirst['totals']));
        $this->assertSame(500 + 1900, array_sum($amountFirst['totals']));
    }
}
