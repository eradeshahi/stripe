<?php

namespace App\Billing\Support;

use App\Billing\Exceptions\BillingException;
use App\Models\Account;
use App\Models\ApiKey;

/**
 * The account + mode the current request, job or console run is acting for. Registered as a scoped
 * singleton; every tenant query reads it through AccountScope and fails closed when it is empty.
 */
final class BillingContext
{
    private ?Account $account = null;

    private bool $livemode = false;

    private ?ApiKey $apiKey = null;

    public function activate(Account $account, bool $livemode, ?ApiKey $apiKey = null): void
    {
        $this->account = $account;
        $this->livemode = $livemode;
        $this->apiKey = $apiKey;
    }

    public function clear(): void
    {
        $this->account = null;
        $this->livemode = false;
        $this->apiKey = null;
    }

    public function active(): bool
    {
        return $this->account !== null;
    }

    public function account(): Account
    {
        return $this->account ?? throw new \LogicException('No billing account is active in this context.');
    }

    public function accountId(): ?string
    {
        return $this->account?->getKey();
    }

    public function livemode(): bool
    {
        return $this->livemode;
    }

    public function apiKey(): ?ApiKey
    {
        return $this->apiKey;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function runAs(Account $account, bool $livemode, callable $fn, ?ApiKey $apiKey = null): mixed
    {
        $previous = [$this->account, $this->livemode, $this->apiKey];
        $this->activate($account, $livemode, $apiKey);

        try {
            return $fn();
        } finally {
            [$this->account, $this->livemode, $this->apiKey] = $previous;
        }
    }

    /** Restricted-key permission check for controllers; secret keys and non-API contexts pass. */
    public function authorize(string $resource, string $level): void
    {
        if ($this->apiKey && ! $this->apiKey->allows($resource, $level)) {
            throw BillingException::forbidden(
                "The provided key ':key' does not have the required permissions for this endpoint. It needs ':resource' with ':level' access.",
                replace: ['key' => $this->apiKey->redacted(), 'resource' => $resource, 'level' => $level],
            );
        }
    }
}
