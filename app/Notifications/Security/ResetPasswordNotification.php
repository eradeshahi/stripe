<?php

namespace App\Notifications\Security;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Queued so the reset request takes the same time whether or not the email exists; encrypted because the job holds the token. */
class ResetPasswordNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(#[\SensitiveParameter] public string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your password')
            ->line('We received a request to reset the password of your dashboard account.')
            ->action('Reset password', $this->url)
            ->line('The link works once and expires in '.config('auth.passwords.users.expire').' minutes. Your two-factor authentication stays on.')
            ->line('If you did not ask for this, ignore this email: your password stays the same.');
    }
}
