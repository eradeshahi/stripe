<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:platform-admin {email : Email of an existing user} {--revoke : Remove platform admin access instead}')]
#[Description('Grant (or with --revoke, remove) access to the /platform operator panel')]
class SetPlatformAdmin extends Command
{
    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No user with this email. Sign up or run billing:account first.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');
        $user->forceFill(['is_platform_admin' => $grant])->save();

        $this->info($grant ? "{$user->email} is now a platform admin." : "{$user->email} is no longer a platform admin.");

        return self::SUCCESS;
    }
}
