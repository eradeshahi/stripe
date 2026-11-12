<?php

namespace App\Console\Commands;

use App\Billing\Services\CustomerReminders;
use Illuminate\Console\Command;

class SendExpiringCardReminders extends Command
{
    protected $signature = 'billing:emails:expiring-cards';

    protected $description = 'Email customers whose subscription card expires at the end of next month (once per card and expiry)';

    public function handle(CustomerReminders $reminders): int
    {
        $reminders->remindExpiringCards();

        return self::SUCCESS;
    }
}
