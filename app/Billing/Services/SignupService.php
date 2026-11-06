<?php

namespace App\Billing\Services;

use App\Billing\Enums\UserRole;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Self-service tenant creation: an unapproved (live-locked) account, its owner and one test-mode secret key. */
class SignupService
{
    public function register(string $name, string $email, string $accountName, string $password): User
    {
        return DB::transaction(function () use ($name, $email, $accountName, $password): User {
            $email = Str::lower(trim($email));

            $account = Account::create([
                'name' => $accountName, 'email' => $email, 'self_service' => true, 'live_enabled' => false,
            ]);

            $user = User::create([
                'name' => $name, 'email' => $email, 'password' => $password,
                'account_id' => $account->id, 'role' => UserRole::Owner,
            ]);

            $key = ApiKey::issue($account, false, name: 'Default secret key');
            $plaintext = $key->plaintext;
            DB::afterCommit(fn () => $this->holdForReveal($user, $plaintext));

            return $user;
        });
    }

    /** The key is revealed once, on the first visit to Developers > API keys. */
    public function pullRevealKey(User $user): ?string
    {
        $encrypted = Cache::pull($this->revealCacheKey($user));

        return $encrypted === null ? null : Crypt::decryptString($encrypted);
    }

    private function holdForReveal(User $user, string $plaintext): void
    {
        Cache::put(
            $this->revealCacheKey($user),
            Crypt::encryptString($plaintext),
            now()->addDays((int) config('billing.signup.key_reveal_days')),
        );
    }

    private function revealCacheKey(User $user): string
    {
        return 'billing:signup-key:'.$user->getKey();
    }
}
