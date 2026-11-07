<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\AccountAccess;
use App\Billing\Support\BillingContext;
use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    public function __construct(private readonly BillingContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken() ?? ($request->getUser() ?: null);

        if (! $token) {
            throw BillingException::unauthenticated(
                'You did not provide an API key. Send it as "Authorization: Bearer sk_test_...".',
                'api_key_missing',
            );
        }

        $key = preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{16,}$/', $token) ? ApiKey::findByToken($token) : null;

        if (! $key) {
            throw BillingException::unauthenticated('Invalid API Key provided: :key', replace: ['key' => $this->mask($token)]);
        }

        if (! $key->isUsable() || ! $key->account) {
            throw BillingException::unauthenticated("The API key ':value' is expired or revoked.", 'api_key_expired', replace: ['value' => $key->redacted()]);
        }

        AccountAccess::assertApiAllowed($key->account, $key->livemode);

        // Restricted keys fail closed: a route that does not declare billing.scope is off limits to them.
        if ($key->isRestricted() && ! $this->routeDeclaresScope($request)) {
            throw BillingException::forbidden("The provided key ':value' does not have access to this endpoint.", replace: ['value' => $key->redacted()]);
        }

        $this->touch($key);

        $request->attributes->set('billing.account_id', $key->account_id);
        $request->attributes->set('billing.livemode', $key->livemode);
        $request->attributes->set('billing.key_prefix', $key->prefix);

        return $this->context->runAs($key->account, $key->livemode, fn () => $next($request), $key);
    }

    private function routeDeclaresScope(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, 'billing.scope:') || str_starts_with($middleware, EnforceKeyScope::class.':'))) {
                return true;
            }
        }

        return false;
    }

    private function mask(string $token): string
    {
        return substr($token, 0, 8).'****'.substr($token, -4);
    }

    private function touch(ApiKey $key): void
    {
        if ($key->last_used_at === null || $key->last_used_at->diffInSeconds(now()) > 60) {
            ApiKey::query()->whereKey($key->getKey())->update(['last_used_at' => now()]);
        }
    }
}
