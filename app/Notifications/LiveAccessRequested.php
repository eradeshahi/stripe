<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells platform admins that an account is waiting for live-mode review. */
class LiveAccessRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Account $account, private readonly User $requester) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The name and email come from the public signup form: escaped so they cannot render as Markdown links.
        return (new MailMessage)
            ->subject('Live access requested - '.$this->account->name)
            ->line(self::plain($this->requester->email).' requested live mode for '.self::plain($this->account->name)." ({$this->account->id}).")
            ->action('Review accounts', url('/platform/accounts'));
    }

    public static function plain(string $value): string
    {
        return addcslashes($value, '\\`*_[]()#|~');
    }
}
