<?php

namespace App\Billing\Jobs;

use App\Billing\Services\CustomerNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendCustomerReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param  array<string, mixed>  $data */
    public function __construct(
        public readonly string $type,
        public readonly string $accountId,
        public readonly bool $livemode,
        public readonly string $objectId,
        public readonly string $key,
        public readonly array $data,
    ) {}

    public function handle(CustomerNotifier $notifier): void
    {
        $notifier->remind($this->type, $this->accountId, $this->livemode, $this->objectId, $this->key, $this->data);
    }
}
