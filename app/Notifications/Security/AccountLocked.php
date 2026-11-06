<?php

namespace App\Notifications\Security;

use App\Notifications\Concerns\RendersInRecipientLocale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountLocked extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use RendersInRecipientLocale;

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
        return $this->localized($notifiable, fn () => (new MailMessage)
            ->subject(__('Your account was locked'))
            ->line(__('Your dashboard account was locked after too many failed sign-in attempts.'))
            ->action(__('Unlock my account'), $this->unlockUrl)
            ->line(__('The link works once and expires in :hours hours. If the failed attempts were not yours, someone may be guessing your password: unlock, then change your password.', ['hours' => config('security.login.unlock_link_hours')])));
    }
}
