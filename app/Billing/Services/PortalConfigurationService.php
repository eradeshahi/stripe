<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\RedirectUrlGuard;
use App\Http\Rules\Metadata;
use App\Models\BillingPortalConfiguration;
use App\Models\Price;
use App\Models\Product;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PortalConfigurationService
{
    public const FEEDBACK = ['customer_service', 'low_quality', 'missing_features', 'other', 'switched_service', 'too_complex', 'too_expensive', 'unused'];

    private const FIELDS = ['name', 'active', 'default_return_url', 'business_profile', 'features', 'login_page', 'metadata'];

    public function __construct(private readonly EventRecorder $events, private readonly RedirectUrlGuard $redirects) {}

    /** @return array<string, array<string, mixed>> */
    public static function defaultFeatures(): array
    {
        return [
            'customer_update' => ['enabled' => false, 'allowed_updates' => []],
            'invoice_history' => ['enabled' => true],
            'payment_method_update' => ['enabled' => false],
            'subscription_cancel' => [
                'enabled' => false,
                'mode' => 'at_period_end',
                'proration_behavior' => 'none',
                'cancellation_reason' => ['enabled' => false, 'options' => []],
            ],
            'subscription_update' => [
                'enabled' => false,
                'default_allowed_updates' => [],
                'products' => [],
                'proration_behavior' => 'create_prorations',
                'billing_cycle_anchor' => 'unchanged',
                'schedule_at_period_end' => ['conditions' => []],
                'trial_update_behavior' => 'end_trial',
            ],
            'subscription_pause' => ['enabled' => false],
        ];
    }

    /** The account's default configuration, created with safe defaults on first use. */
    public function default(): BillingPortalConfiguration
    {
        $existing = BillingPortalConfiguration::query()->where('default_flag', true)->first();

        if ($existing) {
            return $existing;
        }

        try {
            return DB::transaction(function (): BillingPortalConfiguration {
                $config = BillingPortalConfiguration::create([
                    'name' => 'Default configuration',
                    'default_flag' => true,
                    'business_profile' => [],
                    'features' => self::defaultFeatures(),
                ]);
                $this->events->record('billing_portal.configuration.created', $config);

                return $config;
            });
        } catch (UniqueConstraintViolationException) {
            return BillingPortalConfiguration::query()->where('default_flag', true)->firstOrFail();
        }
    }

    /** @param  array<string, mixed>  $input */
    public function create(array $input): BillingPortalConfiguration
    {
        $this->default();
        $input = $this->booleans($input);
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        if (! isset($input['features'])) {
            throw new BillingException('Missing required param: features.', param: 'features', errorCode: 'parameter_missing');
        }

        $data = $this->validate($input);
        $features = $this->features(self::defaultFeatures(), $data['features'] ?? []);

        return DB::transaction(function () use ($data, $features): BillingPortalConfiguration {
            $config = BillingPortalConfiguration::create([
                'name' => $data['name'] ?? null,
                'active' => (bool) ($data['active'] ?? true),
                'default_return_url' => $this->redirects->assert($data['default_return_url'] ?? null, 'default_return_url'),
                'business_profile' => $data['business_profile'] ?? [],
                'features' => $features,
                'metadata' => Metadata::normalize($data['metadata'] ?? null) ?: null,
            ]);
            $this->events->record('billing_portal.configuration.created', $config);

            return $config;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(BillingPortalConfiguration $config, array $input): BillingPortalConfiguration
    {
        $input = $this->booleans($input);
        CouponService::rejectUnknownParameters($input, self::FIELDS);
        $data = $this->validate($input);

        if (array_key_exists('active', $data) && ! $data['active'] && $config->isDefault()) {
            throw BillingException::invalid('The default configuration cannot be deactivated.', 'active');
        }

        $before = $config->only(['name', 'active', 'default_return_url', 'business_profile', 'features', 'metadata']);

        if (isset($data['features'])) {
            $config->features = $this->features($config->features, $data['features']);
        }

        foreach (['name', 'active', 'business_profile'] as $key) {
            if (array_key_exists($key, $data)) {
                $config->{$key} = $key === 'business_profile' ? $this->merge($config->business_profile ?? [], $data[$key] ?? []) : $data[$key];
            }
        }

        if (array_key_exists('default_return_url', $data)) {
            $config->default_return_url = $this->redirects->assert($data['default_return_url'], 'default_return_url');
        }

        if (isset($data['metadata'])) {
            $config->metadata = Metadata::normalize([...($config->metadata ?? []), ...$data['metadata']]) ?: null;
        }

        return DB::transaction(function () use ($config, $before): BillingPortalConfiguration {
            if ($config->isDirty()) {
                $previous = array_intersect_key($before, $config->getDirty());
                $config->save();
                $this->events->record('billing_portal.configuration.updated', $config, $previous);
            }

            return $config;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input): array
    {
        $enabled = ['enabled' => ['nullable', 'boolean']];
        $unknown = is_array($input['features'] ?? null) ? array_key_first(array_diff_key($input['features'], self::defaultFeatures())) : null;

        if ($unknown !== null) {
            throw new BillingException("Received unknown parameter: features[{$unknown}]", param: "features[{$unknown}]", errorCode: 'parameter_unknown');
        }

        $data = Validator::validate($input, [
            'name' => ['nullable', 'string', 'max:256'],
            'active' => ['nullable', 'boolean'],
            'default_return_url' => ['nullable', 'string'],
            'business_profile' => ['nullable', 'array'],
            'business_profile.headline' => ['nullable', 'string', 'max:60'],
            'business_profile.privacy_policy_url' => ['nullable', 'url:http,https', 'max:2048'],
            'business_profile.terms_of_service_url' => ['nullable', 'url:http,https', 'max:2048'],
            'features' => ['nullable', 'array'],
            'features.customer_update.enabled' => $enabled['enabled'],
            'features.customer_update.allowed_updates' => ['nullable', 'array'],
            'features.customer_update.allowed_updates.*' => [Rule::in(['address', 'email', 'name', 'phone', 'shipping', 'tax_id'])],
            'features.invoice_history.enabled' => $enabled['enabled'],
            'features.payment_method_update.enabled' => $enabled['enabled'],
            'features.subscription_cancel.enabled' => $enabled['enabled'],
            'features.subscription_cancel.mode' => ['nullable', Rule::in(['at_period_end', 'immediately'])],
            'features.subscription_cancel.proration_behavior' => ['nullable', Rule::in(['none', 'create_prorations', 'always_invoice'])],
            'features.subscription_cancel.cancellation_reason.enabled' => $enabled['enabled'],
            'features.subscription_cancel.cancellation_reason.options' => ['nullable', 'array'],
            'features.subscription_cancel.cancellation_reason.options.*' => [Rule::in(self::FEEDBACK)],
            'features.subscription_update.enabled' => $enabled['enabled'],
            'features.subscription_update.default_allowed_updates' => ['nullable', 'array'],
            'features.subscription_update.default_allowed_updates.*' => [Rule::in(['price', 'quantity', 'promotion_code'])],
            'features.subscription_update.products' => ['nullable', 'array', 'max:10'],
            'features.subscription_update.products.*.product' => ['required', 'string'],
            'features.subscription_update.products.*.prices' => ['required', 'array', 'min:1', 'max:10'],
            'features.subscription_update.products.*.prices.*' => ['string'],
            'features.subscription_update.products.*.adjustable_quantity' => ['nullable', 'array'],
            'features.subscription_update.products.*.adjustable_quantity.enabled' => $enabled['enabled'],
            'features.subscription_update.products.*.adjustable_quantity.minimum' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'features.subscription_update.products.*.adjustable_quantity.maximum' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'features.subscription_update.proration_behavior' => ['nullable', Rule::in(['none', 'create_prorations', 'always_invoice'])],
            'features.subscription_update.billing_cycle_anchor' => ['nullable', Rule::in(['now', 'unchanged'])],
            'features.subscription_update.schedule_at_period_end.conditions' => ['nullable', 'array', 'max:2'],
            'features.subscription_update.schedule_at_period_end.conditions.*.type' => ['required', Rule::in(['decreasing_item_amount', 'shortening_interval'])],
            'features.subscription_update.trial_update_behavior' => ['nullable', Rule::in(['continue_trial', 'end_trial'])],
            'features.subscription_pause.enabled' => $enabled['enabled'],
            'metadata' => ['nullable', new Metadata],
        ]);

        if ($data['features']['payment_method_update']['enabled'] ?? false) {
            throw BillingException::invalid('payment_method_update is not supported.', 'features[payment_method_update][enabled]');
        }

        return $data;
    }

    /**
     * @param  array<string, array<string, mixed>>  $base
     * @param  array<string, array<string, mixed>>  $changes
     * @return array<string, array<string, mixed>>
     */
    private function features(array $base, array $changes): array
    {
        $features = $this->merge(self::defaultFeatures(), $base);
        $features = $this->merge($features, $changes);

        $cancel = $features['subscription_cancel'];

        if ($cancel['proration_behavior'] === 'always_invoice') {
            throw BillingException::invalid('always_invoice is not valid for subscription_cancel.', 'features[subscription_cancel][proration_behavior]');
        }

        if ($cancel['proration_behavior'] === 'create_prorations' && $cancel['mode'] !== 'immediately') {
            throw BillingException::invalid('create_prorations on cancel requires mode=immediately.', 'features[subscription_cancel][proration_behavior]');
        }

        $update = &$features['subscription_update'];
        $update['default_allowed_updates'] = array_values(array_unique($update['default_allowed_updates']));
        $needsProducts = array_intersect($update['default_allowed_updates'], ['price', 'quantity']) !== [];

        if ($update['enabled'] && $needsProducts && $update['products'] === []) {
            throw BillingException::invalid('subscription_update needs products when price or quantity updates are allowed.', 'features[subscription_update][products]');
        }

        $update['products'] = array_map(fn (array $entry) => $this->product($entry), $update['products']);

        return $features;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function product(array $entry): array
    {
        $product = Product::query()->find($entry['product']) ?? throw BillingException::missing("No such product: '{$entry['product']}'", 'features[subscription_update][products]');
        $prices = array_values(array_unique($entry['prices']));

        foreach ($prices as $id) {
            $price = Price::query()->find($id) ?? throw BillingException::missing("No such price: '{$id}'", 'features[subscription_update][products]');

            if ($price->product_id !== $product->id || ! $price->isRecurring()) {
                throw BillingException::invalid("Price {$id} must be a recurring price of product {$product->id}.", 'features[subscription_update][products]');
            }
        }

        $quantity = $entry['adjustable_quantity'] ?? [];

        return [
            'product' => $product->id,
            'prices' => $prices,
            'adjustable_quantity' => [
                'enabled' => (bool) ($quantity['enabled'] ?? false),
                'minimum' => (int) ($quantity['minimum'] ?? 0),
                'maximum' => (int) ($quantity['maximum'] ?? 99),
            ],
        ];
    }

    /**
     * Nested objects merge key by key; lists and scalars replace.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function merge(array $base, array $changes): array
    {
        foreach ($changes as $key => $value) {
            $base[$key] = is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null) && ! array_is_list($base[$key])
                ? $this->merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function booleans(array $input): array
    {
        foreach ($input as $key => $value) {
            if ($key === 'metadata') {
                continue;
            }

            if (is_array($value)) {
                $input[$key] = $this->booleans($value);
            } elseif (in_array($key, ['enabled', 'active'], true) && in_array($value, ['true', 'false'], true)) {
                $input[$key] = $value === 'true';
            }
        }

        return $input;
    }
}
