<?php

namespace App\Notifications\Security;

use App\Billing\Support\JalaliDate;
use App\Billing\Support\Locale;
use App\Notifications\Concerns\RendersInRecipientLocale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Was this you?" emails about the user's own account. */
class SecurityAlert extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersInRecipientLocale;

    public const NEW_DEVICE = 'new_device';

    public const PASSWORD_CHANGED = 'password_changed';

    public const MFA_ENABLED = 'mfa_enabled';

    public const MFA_DISABLED = 'mfa_disabled';

    public const RECOVERY_CODE_USED = 'recovery_code_used';

    public const SESSIONS_REVOKED = 'sessions_revoked';

    private const SUBJECTS = [
        self::NEW_DEVICE => ['New sign-in to your account', 'Your account was just signed in to from a new device or network.'],
        self::PASSWORD_CHANGED => ['Your password was changed', 'The password of your account was changed and your other sessions were signed out.'],
        self::MFA_ENABLED => ['Two-factor authentication enabled', 'Two-factor authentication was turned on for your account.'],
        self::MFA_DISABLED => ['Two-factor authentication disabled', 'Two-factor authentication was turned off for your account.'],
        self::RECOVERY_CODE_USED => ['A recovery code was used', 'One of your two-factor recovery codes was used to sign in. Each code works once; regenerate them if you are running low.'],
        self::SESSIONS_REVOKED => ['Other sessions signed out', 'All other sessions of your account were signed out.'],
    ];

    public function __construct(public string $type, public ?string $ip = null, public ?string $userAgent = null)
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
        [$subject, $line] = self::SUBJECTS[$this->type];

        return $this->localized($notifiable, fn () => (new MailMessage)
            ->subject(__($subject))
            ->line(__($line))
            ->line(__('Time: :time (UTC)', ['time' => Locale::isPersian() ? JalaliDate::format(now(), 'd MMMM yyyy HH:mm', 'UTC') : now()->toDayDateTimeString()]))
            ->lineIf($this->ip !== null, __('IP address: :ip', ['ip' => $this->ip]))
            ->lineIf(filled($this->userAgent), __('Browser: :browser', ['browser' => mb_substr((string) $this->userAgent, 0, 200)]))
            ->line(__('If this was not you, reset your password now and contact the owner of your account.')));
    }
}
