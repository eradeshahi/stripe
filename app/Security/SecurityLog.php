<?php

namespace App\Security;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Sign-in and credential events. Every event lands in security_events (also for unknown emails); events about a
 * known user are copied to the audit log of each account they belong to, in both modes, so owners see them.
 */
final class SecurityLog
{
    /** @param  array<string, mixed>  $meta  never passwords, codes or tokens */
    public function record(string $type, ?User $user, array $meta = [], ?string $email = null): void
    {
        $request = app()->bound('request') ? request() : null;
        $ip = $request?->ip();
        $email = $user?->email ?? ($email !== null ? Str::limit(Str::lower(trim($email)), 250, '') : null);

        SecurityEvent::create([
            'user_id' => $user?->getKey(),
            'email' => $email,
            'type' => $type,
            'ip' => $ip,
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 500, '') : null,
            'meta' => $meta ?: null,
        ]);

        if ($user === null) {
            return;
        }

        foreach ($user->accessibleAccounts() as $account) {
            foreach ([false, true] as $livemode) {
                $this->audit($account, $livemode, $type, $user, $meta, $ip);
            }
        }
    }

    /** @param  array<string, mixed>  $meta */
    private function audit(Account $account, bool $livemode, string $type, User $user, array $meta, ?string $ip): void
    {
        // Resolved per call: BillingContext is request-scoped and this class may outlive a request.
        app(BillingContext::class)->runAs($account, $livemode, fn () => AuditLog::create([
            'user_id' => $user->getKey(),
            'user_email' => $user->email,
            'action' => 'auth.'.$type,
            'object_type' => 'user',
            'object_id' => (string) $user->getKey(),
            'after' => $meta ?: null,
            'ip' => $ip,
        ]));
    }
}
