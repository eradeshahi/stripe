<?php

namespace App\Notifications;

use App\Billing\Enums\UserRole;
use App\Billing\Support\JalaliDate;
use App\Billing\Support\Locale;
use App\Models\Account;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification as DashboardNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/** Tells the people who manage an account's webhooks that an endpoint keeps failing or was disabled for it. */
class WebhookEndpointAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const FAILING = 'failing';

    public const DISABLED = 'disabled';

    private const COPY = [
        self::FAILING => [
            'Webhook endpoint failing',
            'Deliveries to :url (:mode) have been failing since :time (UTC).',
            'If they keep failing, the endpoint is disabled automatically three days after the first failure.',
        ],
        self::DISABLED => [
            'Webhook endpoint disabled',
            'We disabled :url (:mode) because its deliveries kept failing for three days. It receives no events until you enable it again.',
            'Enable it under Developers > Webhooks (or with disabled=false), then resend the events you missed from the events list.',
        ],
    ];

    private readonly string $url;

    private readonly bool $livemode;

    private readonly ?int $failingSince;

    /** Plain values, not the endpoint: a tenant model cannot be restored by the queue worker, which runs without a context. */
    public function __construct(private readonly Account $account, WebhookEndpoint $endpoint, private readonly string $type)
    {
        $this->url = $endpoint->url;
        $this->livemode = (bool) $endpoint->livemode;
        $this->failingSince = $endpoint->first_failure_at?->getTimestamp();
        $this->afterCommit();
    }

    /** @return Collection<int, User> owners, admins and developers of the account */
    public static function recipients(Account $account): Collection
    {
        $roles = [UserRole::Owner, UserRole::Admin, UserRole::Developer];

        return User::query()
            ->where(fn (Builder $q) => $q->where('account_id', $account->getKey())->whereIn('role', $roles))
            ->orWhereHas('memberships', fn (Builder $q) => $q->whereKey($account->getKey())
                ->whereIn('account_user.role', array_map(fn (UserRole $role) => $role->value, $roles)))
            ->get();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->localized($notifiable, function (): MailMessage {
            [$subject, $what, $next] = self::COPY[$this->type];

            return (new MailMessage)
                ->subject(__($subject).' - '.$this->account->name)
                ->line($this->body($what))
                ->line(__($next))
                ->action(__('Open webhooks'), url('/dashboard/webhook-endpoints'));
        });
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->localized($notifiable, function (): array {
            [$title, $what, $next] = self::COPY[$this->type];

            return DashboardNotification::make()
                ->title(__($title).' - '.$this->account->name)
                ->body($this->body($what).' '.__($next))
                ->status($this->type === self::DISABLED ? 'danger' : 'warning')
                ->getDatabaseMessage();
        });
    }

    private function body(string $line): string
    {
        $since = $this->failingSince !== null ? CarbonImmutable::createFromTimestampUTC($this->failingSince) : CarbonImmutable::now('UTC');

        return __($line, [
            'url' => $this->url,
            'mode' => __($this->livemode ? 'live mode' : 'test mode'),
            'time' => Locale::isPersian() ? JalaliDate::format($since, 'd MMMM yyyy HH:mm', 'UTC') : $since->toDayDateTimeString(),
        ]);
    }

    private function localized(object $notifiable, \Closure $build): mixed
    {
        return Locale::run($notifiable instanceof User ? Locale::forUser($notifiable, $this->account) : Locale::DEFAULT, $build);
    }
}
