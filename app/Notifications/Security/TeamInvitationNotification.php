<?php

namespace App\Notifications\Security;

use App\Billing\Support\Locale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $accountName, public string $role, #[\SensitiveParameter] public string $url, public ?string $language = null)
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
        return Locale::run(Locale::normalize($this->language) ?? Locale::DEFAULT, fn () => (new MailMessage)
            ->subject(__('You were invited to :account', ['account' => $this->accountName]))
            ->line(__('You were invited to join :account as :role.', ['account' => $this->accountName, 'role' => Locale::value($this->role)]))
            ->action(__('Accept invitation'), $this->url)
            ->line(__('You choose your own password. The link works once and expires in :hours hours.', ['hours' => config('security.invitation_hours')])));
    }
}
