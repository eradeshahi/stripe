<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells platform admins that an account is waiting for live-mode review. */
class LiveAccessRequested extends Notification
{
    public function __construct(private readonly Account $account, private readonly User $requester) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Live access requested - '.$this->account->name)
            ->line("{$this->requester->email} requested live mode for {$this->account->name} ({$this->account->id}).")
            ->action('Review accounts', url('/platform/accounts'));
    }
}
