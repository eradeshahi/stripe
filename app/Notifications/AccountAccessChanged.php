<?php

namespace App\Notifications;

use App\Models\Account;
use App\Notifications\Concerns\RendersInRecipientLocale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells account owners about a platform decision. Queued: a mail outage must not fail the committed decision. */
class AccountAccessChanged extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersInRecipientLocale;

    private const COPY = [
        'live_approved' => ['Live mode is enabled', 'Your account was approved. You can now create live API keys and use live mode.'],
        'live_revoked' => ['Live mode was turned off', 'Live access was revoked for your account. Live API requests are refused until it is approved again.'],
        'suspended' => ['Your account was suspended', 'API keys are rejected and the dashboard is read-only. Existing subscriptions keep renewing and webhooks keep flowing.'],
        'unsuspended' => ['Your account was restored', 'API keys and the dashboard work again.'],
    ];

    public function __construct(private readonly Account $account, private readonly string $change, private readonly ?string $reason = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $line] = self::COPY[$this->change];

        return $this->localized($notifiable, function () use ($subject, $line) {
            $mail = (new MailMessage)->subject(__($subject).' - '.$this->account->name)->line(__($line));

            return $this->reason ? $mail->line(__('Reason: :reason', ['reason' => LiveAccessRequested::plain($this->reason)])) : $mail;
        });
    }
}
