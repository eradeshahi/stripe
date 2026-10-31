<?php

namespace App\Security;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Sign-in throttling that never depends on whether the email exists. Per email + IP: after max_attempts failures
 * the pair is locked for lockout_seconds, doubling with every further lockout in 24h up to max_lockout_seconds.
 * Per IP: ip_max_attempts failures (any email) within ip_decay_seconds lock the IP for the rest of the window.
 */
final class LoginThrottle
{
    /** Seconds until the pair may try again, or 0. */
    public function availableIn(string $email, ?string $ip): int
    {
        $now = now()->getTimestamp();
        $until = max((int) $this->cache()->get($this->key('lock', $email, $ip), 0), (int) $this->cache()->get($this->ipKey('lock', $ip), 0));

        return max(0, $until - $now);
    }

    /** Records a failure; returns the lockout in seconds when this failure triggered one. */
    public function hit(string $email, ?string $ip): int
    {
        $config = config('security.login');
        $cache = $this->cache();
        $now = now()->getTimestamp();
        $lockout = 0;

        $failures = $this->increment($this->key('failures', $email, $ip), 86400);

        if ($failures >= $config['max_attempts']) {
            $lockouts = $this->increment($this->key('lockouts', $email, $ip), 86400);
            $lockout = min($config['lockout_seconds'] * 2 ** ($lockouts - 1), $config['max_lockout_seconds']);
            $cache->put($this->key('lock', $email, $ip), $now + $lockout, $lockout);
            $cache->forget($this->key('failures', $email, $ip));
        }

        $ipFailures = $this->increment($this->ipKey('failures', $ip), $config['ip_decay_seconds']);

        if ($ipFailures === $config['ip_max_attempts']) {
            $cache->put($this->ipKey('lock', $ip), $now + $config['ip_decay_seconds'], $config['ip_decay_seconds']);
            $lockout = max($lockout, $config['ip_decay_seconds']);
        }

        return (int) $lockout;
    }

    public function clear(string $email, ?string $ip): void
    {
        foreach (['failures', 'lockouts', 'lock'] as $kind) {
            $this->cache()->forget($this->key($kind, $email, $ip));
        }
    }

    private function increment(string $key, int $ttl): int
    {
        $cache = $this->cache();
        $cache->add($key, 0, $ttl);

        return (int) $cache->increment($key);
    }

    private function key(string $kind, string $email, ?string $ip): string
    {
        return 'security:login:'.$kind.':'.hash('sha256', Str::lower(trim($email)).'|'.$ip);
    }

    private function ipKey(string $kind, ?string $ip): string
    {
        return 'security:login:ip-'.$kind.':'.hash('sha256', (string) $ip);
    }

    private function cache(): Repository
    {
        return Cache::store();
    }
}
