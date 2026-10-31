<?php

namespace App\Notifications\Security;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountLocked extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $unlockUrl)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your account was locked')
            ->line('Your dashboard account was locked after too many failed sign-in attempts.')
            ->action('Unlock my account', $this->unlockUrl)
            ->line('The link works once and expires in '.config('security.login.unlock_link_hours').' hours. If the failed attempts were not yours, someone may be guessing your password: unlock, then change your password.');
    }
}
