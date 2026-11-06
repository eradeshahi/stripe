<?php

namespace App\Billing\Services;

use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Notifications\LiveAccessRequested;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/** Getting-started steps for new accounts, with completion derived from the account's own data (test mode). */
class OnboardingChecklist
{
    public function __construct(private readonly BillingContext $context, private readonly AuditLogger $audit) {}

    /** @return list<array{key: string, label: string, hint: string, done: bool}> */
    public function steps(Account $account): array
    {
        $test = $this->context->runAs($account, false, fn () => [
            'catalog' => Price::query()->exists(),
            'webhook' => WebhookEndpoint::query()->exists(),
            'clock' => Subscription::query()->whereHas('customer', fn ($q) => $q->whereNotNull('test_clock_id'))->exists(),
        ]);

        $keys = ApiKey::query()->where('account_id', $account->getKey())->where('livemode', false)->whereNull('revoked_at');

        return [
            ['key' => 'catalog', 'label' => 'Create a product and price', 'hint' => 'Define what you sell.', 'done' => $test['catalog']],
            ['key' => 'webhook', 'label' => 'Add a webhook endpoint', 'hint' => 'Receive invoice.payment_requested and other events.', 'done' => $test['webhook']],
            ['key' => 'api_key', 'label' => 'Create and use an API key', 'hint' => 'Make a request with a test key, or create another one.', 'done' => (clone $keys)->whereNotNull('last_used_at')->exists() || (clone $keys)->count() > 1],
            ['key' => 'test_clock', 'label' => 'Test a subscription with a test clock', 'hint' => 'Attach a customer to a test clock and advance time.', 'done' => $test['clock']],
            ['key' => 'live_access', 'label' => 'Request live access', 'hint' => 'The platform team reviews your account before live mode unlocks.', 'done' => $account->live_enabled || $account->live_requested_at !== null],
        ];
    }

    /** Shown to young accounts until every step is done, and to any locked account that can still request live access. */
    public function applies(Account $account): bool
    {
        if (! $account->live_enabled && $account->live_requested_at === null) {
            return true;
        }

        return $account->created_at->gte(now()->subDays((int) config('billing.onboarding.checklist_days')))
            && collect($this->steps($account))->contains('done', false);
    }

    public function requestLive(Account $account, User $user): void
    {
        // The gate resolves the role in the active context, so the account must be that context's account.
        abort_unless($this->context->accountId() === $account->getKey() && Gate::forUser($user)->allows('account.manage'), 403);

        $requestedAt = now();

        // Guarded update: a double click or a concurrent request records (and notifies) once.
        $claimed = Account::query()->whereKey($account->getKey())
            ->where('live_enabled', false)->whereNull('live_requested_at')
            ->update(['live_requested_at' => $requestedAt]);

        $account->refresh();

        if ($claimed === 0) {
            return;
        }

        $this->audit->record('account.live_access_requested', $account, null, ['live_requested_at' => $requestedAt->toIso8601String()]);

        Notification::send(User::query()->where('is_platform_admin', true)->get(), new LiveAccessRequested($account, $user));
    }
}
