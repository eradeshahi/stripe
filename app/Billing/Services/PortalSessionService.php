<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Clock;
use App\Billing\Support\RedirectUrlGuard;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
use App\Models\Customer;
use App\Models\PromotionCode;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Portal sessions authenticate the customer by URL secret alone, so the secret is short-lived (5 minutes to first
 * open) and single-use: opening it swaps it for a separate access token that lives in an HttpOnly cookie.
 */
class PortalSessionService
{
    public const LINK_TTL_MINUTES = 5;

    public const ACCESS_TTL_MINUTES = 60;

    public const EMAIL_LINK_TTL_DAYS = 7;

    private const FIELDS = ['customer', 'configuration', 'return_url', 'locale', 'flow_data'];

    /** Flow type => the configuration feature that must be enabled for it. */
    private const FLOWS = [
        'subscription_cancel' => 'subscription_cancel',
        'subscription_update' => 'subscription_update',
        'subscription_update_confirm' => 'subscription_update',
        'customer_update' => 'customer_update',
    ];

    public function __construct(
        private readonly PortalConfigurationService $configurations,
        private readonly EventRecorder $events,
        private readonly RedirectUrlGuard $redirects,
        private readonly PortalService $portal,
        private readonly DiscountService $discounts,
    ) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): BillingPortalSession
    {
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        $data = Validator::validate($input, [
            'customer' => ['required', 'string'],
            'configuration' => ['nullable', 'string'],
            'return_url' => ['nullable', 'string'],
            'locale' => ['nullable', 'string', 'max:20'],
            'flow_data' => ['nullable', 'array'],
            'flow_data.type' => ['required_with:flow_data', 'string'],
            'flow_data.after_completion.type' => ['nullable', Rule::in(['hosted_confirmation', 'portal_homepage', 'redirect'])],
            'flow_data.after_completion.hosted_confirmation.custom_message' => ['nullable', 'string', 'max:500'],
            'flow_data.after_completion.redirect.return_url' => ['nullable', 'string'],
            'flow_data.subscription_cancel.subscription' => ['nullable', 'string'],
            'flow_data.subscription_update.subscription' => ['nullable', 'string'],
            'flow_data.subscription_update_confirm.subscription' => ['nullable', 'string'],
            'flow_data.subscription_update_confirm.items' => ['nullable', 'array', 'size:1'],
            'flow_data.subscription_update_confirm.items.*.id' => ['required', 'string'],
            'flow_data.subscription_update_confirm.items.*.price' => ['nullable', 'string'],
            'flow_data.subscription_update_confirm.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'flow_data.subscription_update_confirm.discounts' => ['nullable', 'array', 'max:1'],
            'flow_data.subscription_update_confirm.discounts.*.coupon' => ['nullable', 'string'],
            'flow_data.subscription_update_confirm.discounts.*.promotion_code' => ['nullable', 'string'],
        ]);

        $customer = Customer::query()->find($data['customer']) ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $data['customer']]);
        $config = isset($data['configuration']) ? $this->findConfiguration($data['configuration']) : $this->configurations->default();
        $returnUrl = $this->redirects->assert($data['return_url'] ?? null, 'return_url') ?? $config->default_return_url;
        $flow = isset($data['flow_data']) ? $this->flow($data['flow_data'], $customer, $config) : null;
        $secret = Str::random(48);

        $session = DB::transaction(function () use ($customer, $config, $returnUrl, $flow, $data, $secret): BillingPortalSession {
            $session = BillingPortalSession::create([
                'customer_id' => $customer->id,
                'configuration_id' => $config->id,
                'return_url' => $returnUrl,
                'locale' => $data['locale'] ?? null,
                'flow' => $flow,
                'secret_hash' => hash('sha256', $secret),
                'expires_at' => now()->addMinutes(self::LINK_TTL_MINUTES),
            ]);
            $this->events->record('billing_portal.session.created', $session);

            return $session;
        });

        $session->url = url('/p/'.$secret);

        return $session;
    }

    /**
     * The portal link in a customer email: single-use like every portal link, but it waits days to be opened. Its
     * expiry is wall time even when the email is built at a test clock's frozen time.
     */
    public function emailLink(Customer $customer): string
    {
        $config = $this->configurations->default();
        $secret = Str::random(48);

        DB::transaction(function () use ($customer, $config, $secret): void {
            $session = BillingPortalSession::create([
                'customer_id' => $customer->id,
                'configuration_id' => $config->id,
                'return_url' => $config->default_return_url,
                'secret_hash' => hash('sha256', $secret),
                'emailed' => true,
                'expires_at' => app(Clock::class)->wall()->addDays(self::EMAIL_LINK_TTL_DAYS),
            ]);
            $this->events->record('billing_portal.session.created', $session);
        });

        return url('/p/'.$secret);
    }

    /**
     * Unauthenticated: swaps a link secret for an access cookie value. Returns null for unknown, expired or used links.
     *
     * @return array{session: BillingPortalSession, account: Account, cookie: string}|null
     */
    public function open(string $secret): ?array
    {
        $found = $this->unopened($secret);
        $account = $found ? Account::query()->find($found->account_id) : null;

        if (! $found || ! $account) {
            return null;
        }

        $token = Str::random(48);

        $claimed = BillingPortalSession::withoutGlobalScopes()
            ->whereKey($found->id)
            ->whereNull('opened_at')
            ->where('expires_at', '>', now())
            ->update([
                'opened_at' => now(),
                'access_hash' => hash('sha256', $token),
                'access_expires_at' => now()->addMinutes(self::ACCESS_TTL_MINUTES),
            ]);

        return $claimed === 1 ? ['session' => $found->refresh(), 'account' => $account, 'cookie' => $found->id.'.'.$token] : null;
    }

    /** An unused, unexpired link whose customer still exists; nothing is claimed. */
    public function unopened(string $secret): ?BillingPortalSession
    {
        $found = strlen($secret) >= 32 ? BillingPortalSession::withoutGlobalScopes()->where('secret_hash', hash('sha256', $secret))->first() : null;

        return $found && $found->opened_at === null && $found->expires_at->isFuture() && $this->customerExists($found) ? $found : null;
    }

    /** @return array{session: BillingPortalSession, account: Account}|null */
    public function authenticate(?string $cookie): ?array
    {
        [$id, $token] = array_pad(explode('.', (string) $cookie, 2), 2, '');

        $found = $id !== '' && $token !== '' ? BillingPortalSession::withoutGlobalScopes()->find($id) : null;

        if (! $found || ! $found->access_hash || ! hash_equals($found->access_hash, hash('sha256', $token)) || ! $found->access_expires_at?->isFuture() || ! $this->customerExists($found)) {
            return null;
        }

        $account = Account::query()->find($found->account_id);

        return $account ? ['session' => $found, 'account' => $account] : null;
    }

    /** A deleted customer's links and open sessions stop working at once. */
    private function customerExists(BillingPortalSession $session): bool
    {
        return Customer::withoutGlobalScopes()->whereKey($session->customer_id)
            ->where('account_id', $session->account_id)->where('livemode', $session->livemode)->whereNull('deleted_at')->exists();
    }

    /** Deletes sessions whose links and cookies have long expired; run inside a billing context. */
    public function prune(): int
    {
        return BillingPortalSession::query()->where('expires_at', '<', now()->subDay())->delete();
    }

    private function findConfiguration(string $id): BillingPortalConfiguration
    {
        $config = BillingPortalConfiguration::query()->find($id) ?? throw BillingException::noSuch("No such configuration: ':id'", 'configuration', replace: ['id' => $id]);

        if (! $config->active) {
            throw BillingException::invalid('This configuration is not active.', 'configuration');
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $flow
     * @return array<string, mixed>
     */
    private function flow(array $flow, Customer $customer, BillingPortalConfiguration $config): array
    {
        $type = $flow['type'];

        if (! isset(self::FLOWS[$type])) {
            throw new BillingException("flow_data type ':type' is not supported.", param: 'flow_data[type]', errorCode: 'parameter_unsupported', replace: ['type' => $type]);
        }

        if (! $config->featureEnabled(self::FLOWS[$type])) {
            throw new BillingException('The :type feature is not enabled in this configuration.', param: 'flow_data[type]', errorCode: 'portal_feature_disabled', replace: ['type' => $type]);
        }

        $after = $flow['after_completion'] ?? ['type' => 'portal_homepage'];

        if (($after['type'] ?? null) === 'redirect') {
            $this->redirects->assert($after['redirect']['return_url'] ?? null, 'flow_data[after_completion][redirect][return_url]')
                ?? throw new BillingException('Missing required param: flow_data[after_completion][redirect][return_url].', param: 'flow_data[after_completion][redirect][return_url]', errorCode: 'parameter_missing');
        }

        if ($type === 'customer_update') {
            return ['type' => $type, 'after_completion' => $after];
        }

        $subscriptionId = $flow[$type]['subscription'] ?? throw new BillingException('Missing required param: flow_data[:type][subscription].', param: "flow_data[{$type}][subscription]", errorCode: 'parameter_missing', replace: ['type' => $type]);
        $subscription = Subscription::query()->where('customer_id', $customer->id)->with('items.price.product')->find($subscriptionId)
            ?? throw BillingException::noSuch("No such subscription: ':id'", "flow_data[{$type}][subscription]", replace: ['id' => $subscriptionId]);

        $allowed = match ($type) {
            'subscription_cancel' => $this->portal->canCancel($config, $subscription),
            'subscription_update' => $this->portal->switchOptions($config, $subscription) !== [],
            default => true,
        };

        if (! $allowed) {
            throw BillingException::invalid('This subscription cannot be used with a :type flow.', "flow_data[{$type}][subscription]", replace: ['type' => $type]);
        }

        $payload = $type === 'subscription_update_confirm'
            ? $this->confirmPayload($flow[$type], $subscription, $config)
            : ['subscription' => $subscription->id];

        return ['type' => $type, 'after_completion' => $after, $type => $payload];
    }

    /**
     * The merchant-proposed change for subscription_update_confirm; the price must be one the configuration offers.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function confirmPayload(array $data, Subscription $subscription, BillingPortalConfiguration $config): array
    {
        $param = 'flow_data[subscription_update_confirm]';
        $entry = $data['items'][0] ?? throw new BillingException('Missing required param: :param[items].', param: "{$param}[items]", errorCode: 'parameter_missing', replace: ['param' => $param]);
        $item = $subscription->items->firstWhere('id', $entry['id']) ?? throw BillingException::noSuch("No such subscription item: ':id'", "{$param}[items][0][id]", replace: ['id' => $entry['id']]);

        $discounts = [];

        foreach ($data['discounts'] ?? [] as $discount) {
            $source = $this->discounts->resolve($discount['coupon'] ?? null, $discount['promotion_code'] ?? null);
            $discounts[] = array_filter(['coupon' => $discount['coupon'] ?? null, 'promotion_code' => $source instanceof PromotionCode ? $source->id : null]);
        }

        $price = $entry['price'] ?? $item->price_id;
        $quantity = isset($entry['quantity']) ? (int) $entry['quantity'] : null;
        $unchanged = $price === $item->price_id && ($quantity === null || $quantity === $item->quantity);

        if ($unchanged && $discounts === []) {
            throw BillingException::invalid('Nothing to change.', "{$param}[items]");
        }

        if (! $unchanged) {
            try {
                $this->portal->planChange($config, $subscription, $price, $quantity);
            } catch (BillingException $e) {
                throw new BillingException($e->template, param: "{$param}[items][0][".($e->param ?? 'price').']', errorCode: $e->errorCode, replace: $e->replace);
            }
        }

        return [
            'subscription' => $subscription->id,
            'items' => [array_filter(['id' => $item->id, 'price' => $entry['price'] ?? null, 'quantity' => $quantity], fn ($v) => $v !== null)],
            'discounts' => $discounts,
        ];
    }
}
