<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * expand[] support. Controllers call parse() with the fields they document as expandable; resources use
 * value() so an expandable field is an id by default and the full object when requested.
 */
final class Expand
{
    private const ATTRIBUTE = 'billing.expand';

    /** Expanded related objects need read access to the resource they come from (restricted keys). */
    private const RESOURCES = [
        'customer' => 'customers',
        'invoice' => 'invoices',
        'latest_invoice' => 'invoices',
        'payments' => 'payments',
        'subscription' => 'subscriptions',
        'product' => 'products',
        'default_price' => 'prices',
        'price' => 'prices',
        'discounts' => 'coupons',
        'coupon' => 'coupons',
        'promotion' => 'promotion_codes',
        'applies_to' => 'products',
        'test_clock' => 'test_clocks',
        'payment_method' => 'payment_methods',
        'feature' => 'entitlements',
    ];

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    public static function parse(Request $request, array $allowed, bool $list = false): array
    {
        $raw = $request->input('expand', []);
        $paths = [];

        foreach (is_array($raw) ? $raw : [$raw] as $path) {
            if (! is_string($path)) {
                throw BillingException::invalid('Invalid expand parameter.', 'expand');
            }

            $path = $list ? Str::after($path, 'data.') : $path;

            if (! in_array($path, $allowed, true)) {
                throw BillingException::invalid('This property cannot be expanded (:path).', 'expand', replace: ['path' => $path]);
            }

            $paths[] = $path;
        }

        $paths = array_values(array_unique($paths));
        self::authorize($paths);
        $request->attributes->set(self::ATTRIBUTE, $paths);

        return $paths;
    }

    /** @param  list<string>  $paths */
    private static function authorize(array $paths): void
    {
        $context = app(BillingContext::class);

        foreach ($paths as $path) {
            foreach (explode('.', $path) as $segment) {
                if (isset(self::RESOURCES[$segment])) {
                    $context->authorize(self::RESOURCES[$segment], 'read');
                }
            }
        }
    }

    public static function has(Request $request, string $name): bool
    {
        return in_array($name, $request->attributes->get(self::ATTRIBUTE, []), true);
    }

    /** Relation names to eager load for the requested expansions. */
    public static function relations(Request $request): array
    {
        return array_map(Str::camel(...), $request->attributes->get(self::ATTRIBUTE, []));
    }

    /**
     * @param  class-string<JsonResource>  $resource
     * @return array<string, mixed>|string|null
     */
    public static function value(Request $request, string $name, ?string $id, ?Model $related, string $resource): array|string|null
    {
        if ($id === null) {
            return null;
        }

        return $related && self::has($request, $name) ? (new $resource($related))->resolve($request) : $id;
    }
}
