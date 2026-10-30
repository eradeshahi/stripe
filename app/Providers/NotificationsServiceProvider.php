<?php

namespace App\Providers;

use App\Billing\Jobs\SendCustomerNotification;
use App\Billing\Services\CustomerNotifier;
use App\Models\Event;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::created(function (Event $event): void {
            if (in_array($event->type, CustomerNotifier::TYPES, true)) {
                SendCustomerNotification::dispatch($event->id)->afterCommit();
            }
        });
    }
}
