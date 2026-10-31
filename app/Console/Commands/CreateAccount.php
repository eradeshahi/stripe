<?php

namespace App\Console\Commands;

use App\Billing\Support\AccountProvisioner;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:account {name : Account name} {email : Owner email}')]
#[Description('Create an account with an owner user and one test + one live secret key (shown once)')]
class CreateAccount extends Command
{
    public function handle(AccountProvisioner $provisioner): int
    {
        if (User::query()->where('email', $this->argument('email'))->exists()) {
            $this->error('A user with this email already exists.');

            return self::FAILURE;
        }

        $created = $provisioner->create($this->argument('name'), $this->argument('email'));

        $this->info("Account {$created['account']->id} created.");
        $this->line("Owner login:  {$created['user']->email}");
        $this->line("Password:     {$created['password']}");
        $this->line("Test key:     {$created['test_key']}");
        $this->line("Live key:     {$created['live_key']}");
        $this->warn('Store these now: the keys and the password cannot be shown again.');
        $this->line('At first sign-in the owner must choose a new password and set up two-factor authentication.');

        return self::SUCCESS;
    }
}
