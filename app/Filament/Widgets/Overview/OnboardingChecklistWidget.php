<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Services\OnboardingChecklist;
use App\Billing\Support\BillingContext;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class OnboardingChecklistWidget extends Widget
{
    protected string $view = 'filament.widgets.onboarding-checklist';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -20;

    public static function canView(): bool
    {
        $context = app(BillingContext::class);

        return $context->active() && app(OnboardingChecklist::class)->applies($context->account());
    }

    public function requestLiveAccess(): void
    {
        app(OnboardingChecklist::class)->requestLive(app(BillingContext::class)->account(), Auth::user());
    }

    protected function getViewData(): array
    {
        $account = app(BillingContext::class)->account();
        $steps = app(OnboardingChecklist::class)->steps($account);

        return [
            'steps' => $steps,
            'done' => count(array_filter($steps, fn (array $step) => $step['done'])),
            'liveEnabled' => $account->live_enabled,
            'liveRequested' => $account->live_requested_at !== null,
            'canRequest' => Gate::allows('account.manage'),
        ];
    }
}
