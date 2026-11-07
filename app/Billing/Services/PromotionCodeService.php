<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Account;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\PromotionCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PromotionCodeService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): PromotionCode
    {
        $input = $this->booleans($input);

        $data = Validator::validate($input, [
            'promotion' => ['nullable', 'array'],
            'promotion.type' => ['nullable', 'in:coupon'],
            'promotion.coupon' => ['nullable', 'string'],
            'coupon' => ['nullable', 'string'],
            'code' => ['nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9-]+$/'],
            'active' => ['nullable', 'boolean'],
            'customer' => ['nullable', new TenantExists(Customer::class)],
            'expires_at' => ['nullable', 'integer'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'metadata' => ['nullable', new Metadata],
            'restrictions' => ['nullable', 'array'],
            'restrictions.first_time_transaction' => ['nullable', 'boolean'],
            'restrictions.minimum_amount' => ['nullable', 'integer', 'min:1'],
            'restrictions.minimum_amount_currency' => ['nullable', 'string', 'alpha', 'size:3'],
        ]);

        $couponId = $data['promotion']['coupon'] ?? $data['coupon'] ?? null;

        if (! $couponId) {
            throw new BillingException('Missing required param: promotion[coupon].', param: 'promotion[coupon]', errorCode: 'parameter_missing');
        }

        $coupon = Coupon::findPublic($couponId) ?? throw BillingException::noSuch("No such coupon: ':id'", 'promotion[coupon]', replace: ['id' => $couponId]);

        if ($coupon->isExpired() || $coupon->isExhausted()) {
            throw new BillingException("Coupon ':id' is no longer valid.", param: 'promotion[coupon]', errorCode: $coupon->isExpired() ? 'coupon_expired' : 'coupon_redemption_limit', replace: ['id' => $couponId]);
        }

        $requested = isset($data['expires_at']) ? CarbonImmutable::createFromTimestampUTC((int) $data['expires_at']) : null;
        $expiresAt = $requested ?? $coupon->redeem_by;

        if ($requested?->isPast() || ($expiresAt && $coupon->redeem_by && $expiresAt->greaterThan($coupon->redeem_by))) {
            throw BillingException::invalid('expires_at must be in the future and no later than the redeem_by of the coupon.', 'expires_at');
        }

        $max = $data['max_redemptions'] ?? null;

        if ($max !== null && $coupon->max_redemptions !== null && $max > $coupon->max_redemptions) {
            throw BillingException::invalid('max_redemptions cannot exceed the coupon\'s max_redemptions.', 'max_redemptions');
        }

        $minimum = $data['restrictions']['minimum_amount'] ?? null;
        $minimumCurrency = $data['restrictions']['minimum_amount_currency'] ?? null;

        if (($minimum === null) !== ($minimumCurrency === null)) {
            throw BillingException::invalid('minimum_amount and minimum_amount_currency must be set together.', 'restrictions[minimum_amount]');
        }

        $customerId = $data['customer'] ?? null;
        $active = (bool) ($data['active'] ?? true);
        $given = $data['code'] ?? null;

        return DB::transaction(function () use ($coupon, $data, $expiresAt, $max, $minimum, $minimumCurrency, $customerId, $active, $given): PromotionCode {
            $this->lockCodeNamespace();

            $code = $given ?? $this->generateCode($customerId);

            if ($active) {
                $this->assertCodeAvailable($code, $customerId);
            }

            $promotionCode = PromotionCode::create([
                'coupon_id' => $coupon->id,
                'code' => $code,
                'customer_id' => $customerId,
                'active_flag' => $active,
                'expires_at' => $expiresAt,
                'max_redemptions' => $max,
                'first_time_transaction' => (bool) ($data['restrictions']['first_time_transaction'] ?? false),
                'minimum_amount' => $minimum,
                'minimum_amount_currency' => $minimumCurrency !== null ? strtolower($minimumCurrency) : null,
                'metadata' => Metadata::normalize($data['metadata'] ?? null),
            ])->load('coupon');

            $this->events->record('promotion_code.created', $promotionCode);

            return $promotionCode;
        });
    }

    /** @param  array<string, mixed>  $input  only active and metadata are mutable */
    public function update(PromotionCode $promotionCode, array $input): PromotionCode
    {
        CouponService::rejectUnknownParameters($input, ['active', 'metadata']);

        $data = Validator::validate($this->booleans($input), [
            'active' => ['nullable', 'boolean'],
            'metadata' => ['nullable', new Metadata],
        ]);

        return DB::transaction(function () use ($promotionCode, $data): PromotionCode {
            $this->lockCodeNamespace();

            $wasActive = $promotionCode->isActive();
            $previous = [];

            if (isset($data['metadata'])) {
                $merged = Metadata::normalize([...($promotionCode->metadata ?? []), ...$data['metadata']]);

                if ($merged !== ($promotionCode->metadata ?? [])) {
                    $previous['metadata'] = (object) ($promotionCode->metadata ?? []);
                    $promotionCode->metadata = $merged;
                }
            }

            if (isset($data['active']) && (bool) $data['active'] !== $promotionCode->active_flag) {
                if ($data['active']) {
                    if (! $promotionCode->isUsable()) {
                        throw BillingException::invalid('This promotion code cannot be reactivated.', 'active');
                    }

                    $this->assertCodeAvailable($promotionCode->code, $promotionCode->customer_id, $promotionCode->id);
                }

                $promotionCode->active_flag = (bool) $data['active'];
            }

            $promotionCode->save();

            if ($wasActive !== $promotionCode->isActive()) {
                $previous['active'] = $wasActive;
            }

            $this->events->record('promotion_code.updated', $promotionCode, $previous);

            return $promotionCode;
        });
    }

    /** Stripe form bodies send "true"/"false" strings. */
    private function booleans(array $input): array
    {
        $convert = fn ($value) => is_string($value) && in_array($value, ['true', 'false'], true) ? $value === 'true' : $value;

        foreach (['active'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = $convert($input[$key]);
            }
        }

        if (isset($input['restrictions']['first_time_transaction'])) {
            $input['restrictions']['first_time_transaction'] = $convert($input['restrictions']['first_time_transaction']);
        }

        return $input;
    }

    /** Serialises code creation/activation per account (SQLite/MySQL portable, no partial unique index). */
    private function lockCodeNamespace(): void
    {
        Account::query()->whereKey(app(BillingContext::class)->accountId())->lockForUpdate()->first();
    }

    private function assertCodeAvailable(string $code, ?string $customerId, ?string $ignoreId = null): void
    {
        $taken = PromotionCode::query()
            ->with('coupon')
            ->where('code_normalized', strtolower($code))
            ->where('active_flag', true)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId), fn ($q) => $q->whereNull('customer_id'))
            ->get()
            ->contains(fn (PromotionCode $existing) => $existing->isUsable());

        if ($taken) {
            throw BillingException::invalid("An active promotion code with `code: ':code'` already exists.", 'code', replace: ['code' => $code]);
        }
    }

    private function generateCode(?string $customerId): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = '';

            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            try {
                $this->assertCodeAvailable($code, $customerId);

                return $code;
            } catch (BillingException) {
            }
        }

        throw new BillingException('Could not generate a unique promotion code.', status: 500, errorCode: 'api_error');
    }
}
