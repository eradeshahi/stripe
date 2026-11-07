<?php

namespace App\Billing\Services;

use App\Billing\Enums\CouponDuration;
use App\Billing\Exceptions\BillingException;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Coupon;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Coupon lifecycle; takes raw request-style input so the API and the dashboard share the rules. */
class CouponService
{
    public function __construct(private readonly EventRecorder $events) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): Coupon
    {
        $data = Validator::validate($input, [
            'id' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'name' => ['nullable', 'string', 'max:40'],
            'percent_off' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'amount_off' => ['nullable', 'integer', 'min:1'],
            'currency' => ['required_with:amount_off', 'nullable', 'string', 'alpha', 'size:3'],
            'duration' => ['nullable', Rule::enum(CouponDuration::class)],
            'duration_in_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'redeem_by' => ['nullable', 'integer'],
            'applies_to' => ['nullable', 'array'],
            'applies_to.products' => ['nullable', 'array', 'max:500'],
            'applies_to.products.*' => ['string', new TenantExists(Product::class)],
            'metadata' => ['nullable', new Metadata],
        ]);

        $percent = $data['percent_off'] ?? null;
        $amount = $data['amount_off'] ?? null;

        if (($percent === null) === ($amount === null)) {
            throw BillingException::invalid('Specify exactly one of percent_off and amount_off.', 'percent_off');
        }

        $duration = CouponDuration::from($data['duration'] ?? 'once');
        $months = $data['duration_in_months'] ?? null;

        if (($duration === CouponDuration::Repeating) !== ($months !== null)) {
            throw BillingException::invalid(
                $duration === CouponDuration::Repeating ? 'duration_in_months is required when duration is repeating.' : 'duration_in_months can only be set when duration is repeating.',
                'duration_in_months',
            );
        }

        $redeemBy = isset($data['redeem_by']) ? CarbonImmutable::createFromTimestampUTC((int) $data['redeem_by']) : null;

        if ($redeemBy && ($redeemBy->isPast() || $redeemBy->greaterThan(now()->addYears(5)))) {
            throw BillingException::invalid('redeem_by must be in the future and at most 5 years away.', 'redeem_by');
        }

        $publicId = $data['id'] ?? null;

        if ($publicId !== null && Coupon::withTrashed()->where('public_id', $publicId)->exists()) {
            throw $this->exists($publicId);
        }

        try {
            return DB::transaction(function () use ($data, $publicId, $percent, $amount, $duration, $months, $redeemBy): Coupon {
                $coupon = Coupon::create([
                    'public_id' => $publicId,
                    'name' => $data['name'] ?? null,
                    'percent_off' => $percent !== null ? round((float) $percent, 2) : null,
                    'amount_off' => $amount,
                    'currency' => $amount !== null ? strtolower($data['currency']) : null,
                    'duration' => $duration,
                    'duration_in_months' => $months,
                    'max_redemptions' => $data['max_redemptions'] ?? null,
                    'redeem_by' => $redeemBy,
                    'applies_to_products' => array_values(array_unique($data['applies_to']['products'] ?? [])) ?: null,
                    'metadata' => Metadata::normalize($data['metadata'] ?? null),
                ]);

                $this->events->record('coupon.created', $coupon);

                return $coupon;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->exists((string) $publicId);
        }
    }

    /** @param  array<string, mixed>  $input  only name and metadata are mutable */
    public function update(Coupon $coupon, array $input): Coupon
    {
        self::rejectUnknownParameters($input, ['name', 'metadata']);

        $data = Validator::validate($input, [
            'name' => ['nullable', 'string', 'max:40'],
            'metadata' => ['nullable', new Metadata],
        ]);

        $previous = [];

        if (array_key_exists('name', $data) && ($data['name'] ?: null) !== $coupon->name) {
            $previous['name'] = $coupon->name;
            $coupon->name = $data['name'] ?: null;
        }

        if (isset($data['metadata'])) {
            $merged = Metadata::normalize([...($coupon->metadata ?? []), ...$data['metadata']]);

            if ($merged !== ($coupon->metadata ?? [])) {
                $previous['metadata'] = (object) ($coupon->metadata ?? []);
                $coupon->metadata = $merged;
            }
        }

        DB::transaction(function () use ($coupon, $previous): void {
            $coupon->save();
            $this->events->record('coupon.updated', $coupon, $previous);
        });

        return $coupon;
    }

    /** Soft delete: existing discounts keep applying, its promotion codes become permanently inactive. */
    public function delete(Coupon $coupon): Coupon
    {
        DB::transaction(function () use ($coupon): void {
            $coupon->delete();
            $this->events->record('coupon.deleted', $coupon);
        });

        return $coupon;
    }

    /** @param  list<string>  $allowed */
    public static function rejectUnknownParameters(array $input, array $allowed): void
    {
        foreach (array_keys(array_diff_key($input, ['expand' => 1])) as $param) {
            if (! in_array($param, $allowed, true)) {
                throw new BillingException('Received unknown parameter: :param', param: $param, errorCode: 'parameter_unknown', replace: ['param' => $param]);
            }
        }
    }

    private function exists(string $id): BillingException
    {
        return new BillingException("Coupon already exists: ':id'", param: 'id', status: 409, errorCode: 'resource_already_exists', replace: ['id' => $id]);
    }
}
