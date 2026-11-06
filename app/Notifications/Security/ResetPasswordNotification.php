<?php

namespace App\Notifications\Security;

use App\Notifications\Concerns\RendersInRecipientLocale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Queued so the reset request takes the same time whether or not the email exists; encrypted because the job holds the token. */
class ResetPasswordNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use RendersInRecipientLocale;

    public function __construct(#[\SensitiveParameter] public string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->localized($notifiable, fn () => (new MailMessage)
            ->subject(__('Reset your password'))
            ->line(__('We received a request to reset the password of your dashboard account.'))
            ->action(__('Reset password'), $this->url)
            ->line(__('The link works once and expires in :minutes minutes. Your two-factor authentication stays on.', ['minutes' => config('auth.passwords.users.expire')]))
            ->line(__('If you did not ask for this, ignore this email: your password stays the same.')));
    }
}
