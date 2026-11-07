<?php

namespace App\Billing\Services;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Cached MetricsService::overview() per account + mode + currency, so the dashboard does not replay history on
 * every load. A snapshot is keyed by a per-account+mode version; subscription, item, invoice and (non-invoice) discount writes bump that
 * version (one cache increment). A reader takes the current-version snapshot, otherwise the previous one while it
 * is younger than billing.metrics.max_stale_seconds (default 120, 0 = always recompute after a write), otherwise recomputes. `billing:metrics:refresh` recomputes
 * every account on a schedule, so busy accounts are served from a snapshot at most one refresh old.
 */
class MetricsSnapshots
{
    private const TTL_SECONDS = 86400;

    public function __construct(private MetricsService $metrics, private BillingContext $context) {}

    /** @return array{data: array<string, mixed>, computed_at: int} */
    public function get(?string $currency = null, bool $allowStale = true): array
    {
        $currency = $this->metrics->resolveCurrency($currency);
        $account = $this->context->accountId();
        $mode = $this->context->livemode();

        $current = Cache::get($this->key($account, $mode, $currency, $this->version($account, $mode)));

        if ($current !== null) {
            return $current;
        }

        $latest = Cache::get($this->latestKey($account, $mode, $currency));

        if ($allowStale && $latest !== null && now()->getTimestamp() - $latest['computed_at'] < (int) config('billing.metrics.max_stale_seconds')) {
            return $latest;
        }

        return $this->refresh($currency);
    }

    /** @return array<string, mixed> */
    public function overview(?string $currency = null, bool $allowStale = true): array
    {
        return $this->get($currency, $allowStale)['data'];
    }

    /**
     * Recomputes now for the active context; a write landing meanwhile leaves the result one version behind.
     *
     * @return array{data: array<string, mixed>, computed_at: int}
     */
    public function refresh(?string $currency = null): array
    {
        $currency = $this->metrics->resolveCurrency($currency);
        $account = $this->context->accountId();
        $mode = $this->context->livemode();
        $version = $this->version($account, $mode);

        $snapshot = ['data' => $this->metrics->overview($currency, CarbonImmutable::now()), 'computed_at' => now()->getTimestamp()];

        Cache::put($this->key($account, $mode, $currency, $version), $snapshot, self::TTL_SECONDS);
        Cache::put($this->latestKey($account, $mode, $currency), $snapshot, self::TTL_SECONDS);

        return $snapshot;
    }

    /** Recomputes every currency of every account and mode; returns the number of snapshots written. */
    public function refreshAll(): int
    {
        $written = 0;

        Account::query()->each(function (Account $account) use (&$written): void {
            foreach ([false, true] as $livemode) {
                $this->context->runAs($account, $livemode, function () use (&$written, $livemode, $account): void {
                    $mrr = [];

                    foreach ($this->metrics->currencies() ?: ['usd'] as $currency) {
                        $mrr[$currency] = $this->refresh($currency)['data']['mrr'];
                        $written++;
                    }

                    if ($livemode) {
                        Cache::put(self::platformKey((string) $account->getKey()), ['mrr' => array_filter($mrr), 'computed_at' => now()->getTimestamp()], self::TTL_SECONDS);
                    }
                });
            }
        });

        return $written;
    }

    /**
     * Live MRR per currency of the given accounts as of their last full refresh (the platform accounts list reads
     * this instead of replaying subscriptions per row). Accounts never refreshed are left out.
     *
     * @param  list<string>  $accountIds
     * @return array<string, array<string, int>> account id => currency => MRR (zero MRR left out)
     */
    public function platformMrr(array $accountIds): array
    {
        $found = Cache::many(array_map(fn (string $id) => self::platformKey($id), $accountIds));
        $byAccount = [];

        foreach ($accountIds as $id) {
            $snapshot = $found[self::platformKey($id)] ?? null;

            if ($snapshot !== null) {
                $byAccount[$id] = $snapshot['mrr'];
            }
        }

        return $byAccount;
    }

    private static function platformKey(string $account): string
    {
        return "metrics:platform-mrr:{$account}";
    }

    public static function bump(?string $accountId, bool $livemode): void
    {
        if ($accountId === null) {
            return;
        }

        $key = self::versionKey($accountId, $livemode);

        Cache::add($key, 0, self::TTL_SECONDS * 30);
        Cache::increment($key);
    }

    private function version(?string $account, bool $livemode): int
    {
        return (int) Cache::get(self::versionKey((string) $account, $livemode), 0);
    }

    private static function versionKey(string $account, bool $livemode): string
    {
        return "metrics:version:{$account}:".(int) $livemode;
    }

    private function key(?string $account, bool $livemode, string $currency, int $version): string
    {
        return "metrics:overview:v{$version}:{$account}:".(int) $livemode.":{$currency}";
    }

    private function latestKey(?string $account, bool $livemode, string $currency): string
    {
        return "metrics:overview:latest:{$account}:".(int) $livemode.":{$currency}";
    }
}
