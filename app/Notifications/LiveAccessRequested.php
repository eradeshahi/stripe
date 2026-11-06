<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\User;
use App\Notifications\Concerns\RendersInRecipientLocale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells platform admins that an account is waiting for live-mode review. */
class LiveAccessRequested extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersInRecipientLocale;

    public function __construct(private readonly Account $account, private readonly User $requester) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The name and email come from the public signup form: escaped so they cannot render as Markdown links.
        return $this->localized($notifiable, fn () => (new MailMessage)
            ->subject(__('Live access requested').' - '.$this->account->name)
            ->line(__(':email requested live mode for :account (:id).', ['email' => self::plain($this->requester->email), 'account' => self::plain($this->account->name), 'id' => $this->account->id]))
            ->action(__('Review accounts'), url('/platform/accounts')));
    }

    public static function plain(string $value): string
    {
        return addcslashes($value, '\\`*_[]()#|~');
    }
}
