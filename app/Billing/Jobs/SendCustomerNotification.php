<?php

namespace App\Billing\Jobs;

use App\Billing\Services\CustomerNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendCustomerNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly string $eventId) {}

    public function handle(CustomerNotifier $notifier): void
    {
        $notifier->handle($this->eventId);
    }
}
