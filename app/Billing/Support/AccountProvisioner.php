<?php

namespace App\Billing\Support;

use App\Billing\Enums\UserRole;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountProvisioner
{
    /**
     * @return array{account: Account, user: User, password: string, test_key: string, live_key: string}
     */
    public function create(string $name, string $email): array
    {
        return DB::transaction(function () use ($name, $email): array {
            $account = Account::create(['name' => $name, 'email' => $email]);
            $password = Str::password(20, symbols: false);

            // The printed password is single-use in effect: the owner must replace it (and enroll MFA) at first login.
            $user = (new User)->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'account_id' => $account->id,
                'role' => UserRole::Owner,
                'must_change_password' => true,
            ]);
            $user->save();

            return [
                'account' => $account,
                'user' => $user,
                'password' => $password,
                'test_key' => ApiKey::issue($account, false, name: 'Default secret key')->plaintext,
                'live_key' => ApiKey::issue($account, true, name: 'Default secret key')->plaintext,
            ];
        });
    }
}
