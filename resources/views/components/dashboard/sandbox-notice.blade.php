@php
    $context = app(\App\Billing\Support\BillingContext::class);
    $next = $context->active() && ! $context->livemode() ? app(\App\Billing\Services\SandboxReset::class)->nextResetAt($context->account()) : null;
@endphp
@if ($next)
    <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200">
        {{ __('Test mode is a sandbox: its data is deleted on :date. API keys, webhooks and settings are kept.', ['date' => \App\Billing\Support\LocalDate::format($next, 'j M Y H:i')]) }}
        @can('settings.write')
            <a href="{{ \App\Filament\Pages\SandboxSettingsPage::getUrl() }}" class="font-semibold underline">{{ __('Change') }}</a>
        @endcan
    </div>
@endif
