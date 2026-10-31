<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server-side session control. users.sessions_invalidated_at ends every session that started earlier (checked by
 * EnforceSessionTimeouts, works with any session driver); rows of the database session driver are also deleted.
 */
final class UserSessions
{
    public const STARTED_AT = 'security.authenticated_at';

    public const LAST_ACTIVITY = 'security.last_activity';

    /** Ends every session of the user except the current request's one (when it belongs to them). */
    public function invalidateOthers(User $user): void
    {
        $now = now();
        $user->forceFill(['sessions_invalidated_at' => $now, 'remember_token' => Str::random(60)])->saveQuietly();

        $current = $this->currentSessionFor($user);

        if ($current !== null) {
            session()->put(self::STARTED_AT, $now->getTimestamp());
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->when($current, fn ($q) => $q->where('id', '!=', $current))
                ->delete();
        }
    }

    /** @return Collection<int, object{id: string, ip_address: ?string, user_agent: ?string, last_activity: int, current: bool}> */
    public function list(User $user): Collection
    {
        if (config('session.driver') !== 'database') {
            return collect();
        }

        $current = $this->currentSessionFor($user);

        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($row) => (object) [...(array) $row, 'id' => substr(hash('sha256', $row->id), 0, 12), 'current' => $row->id === $current]);
    }

    private function currentSessionFor(User $user): ?string
    {
        if (auth()->id() !== $user->getKey() || ! session()->isStarted()) {
            return null;
        }

        return session()->getId();
    }
}
