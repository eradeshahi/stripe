<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Billing\Support\RedirectUrlGuard;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
use App\Models\Customer;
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

    private const FIELDS = ['customer', 'configuration', 'return_url', 'locale', 'flow_data'];

    private const FLOWS = ['subscription_cancel' => 'subscription_cancel', 'subscription_update' => 'subscription_update'];

    public function __construct(
        private readonly PortalConfigurationService $configurations,
        private readonly EventRecorder $events,
        private readonly RedirectUrlGuard $redirects,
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
        ]);

        $customer = Customer::query()->find($data['customer']) ?? throw BillingException::missing("No such customer: '{$data['customer']}'", 'customer');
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
     * Unauthenticated: swaps a link secret for an access cookie value. Returns null for unknown, expired or used links.
     *
     * @return array{session: BillingPortalSession, account: Account, cookie: string}|null
     */
    public function open(string $secret): ?array
    {
        $found = strlen($secret) >= 32 ? BillingPortalSession::withoutGlobalScopes()->where('secret_hash', hash('sha256', $secret))->first() : null;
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

    /** @return array{session: BillingPortalSession, account: Account}|null */
    public function authenticate(?string $cookie): ?array
    {
        [$id, $token] = array_pad(explode('.', (string) $cookie, 2), 2, '');

        $found = $id !== '' && $token !== '' ? BillingPortalSession::withoutGlobalScopes()->find($id) : null;

        if (! $found || ! $found->access_hash || ! hash_equals($found->access_hash, hash('sha256', $token)) || ! $found->access_expires_at?->isFuture()) {
            return null;
        }

        $account = Account::query()->find($found->account_id);

        return $account ? ['session' => $found, 'account' => $account] : null;
    }

    /** Deletes sessions whose links and cookies have long expired; run inside a billing context. */
    public function prune(): int
    {
        return BillingPortalSession::query()->where('expires_at', '<', now()->subDay())->delete();
    }

    private function findConfiguration(string $id): BillingPortalConfiguration
    {
        $config = BillingPortalConfiguration::query()->find($id) ?? throw BillingException::missing("No such configuration: '{$id}'", 'configuration');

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
            throw new BillingException("flow_data type '{$type}' is not supported.", param: 'flow_data[type]', errorCode: 'parameter_unsupported');
        }

        if (! $config->featureEnabled($type)) {
            throw new BillingException("The {$type} feature is not enabled in this configuration.", param: 'flow_data[type]', errorCode: 'portal_feature_disabled');
        }

        $subscriptionId = $flow[$type]['subscription'] ?? throw new BillingException("Missing required param: flow_data[{$type}][subscription].", param: "flow_data[{$type}][subscription]", errorCode: 'parameter_missing');
        $subscription = Subscription::query()->where('customer_id', $customer->id)->find($subscriptionId)
            ?? throw BillingException::missing("No such subscription: '{$subscriptionId}'", "flow_data[{$type}][subscription]");

        $after = $flow['after_completion'] ?? ['type' => 'portal_homepage'];

        if (($after['type'] ?? null) === 'redirect') {
            $this->redirects->assert($after['redirect']['return_url'] ?? null, 'flow_data[after_completion][redirect][return_url]')
                ?? throw new BillingException('Missing required param: flow_data[after_completion][redirect][return_url].', param: 'flow_data[after_completion][redirect][return_url]', errorCode: 'parameter_missing');
        }

        return ['type' => $type, 'after_completion' => $after, $type => ['subscription' => $subscription->id]];
    }
}
