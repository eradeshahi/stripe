<?php

namespace App\Notifications\Security;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $accountName, public string $role, #[\SensitiveParameter] public string $url)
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
            ->subject("You were invited to {$this->accountName}")
            ->line("You were invited to join {$this->accountName} as {$this->role}.")
            ->action('Accept invitation', $this->url)
            ->line('You choose your own password. The link works once and expires in '.config('security.invitation_hours').' hours.');
    }
}
