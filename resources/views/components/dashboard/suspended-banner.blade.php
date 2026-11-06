@php($reason = app(\App\Billing\Support\BillingContext::class)->account()->suspended_reason)
<div class="mb-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200" role="alert">
    <strong>{{ __('This account is suspended.') }}</strong> {{ __('The dashboard is read-only and API keys are rejected.') }}
    {{ __('Existing subscriptions keep renewing and webhooks keep being delivered.') }}
    @if ($reason) <span>{{ __('Reason: :reason', ['reason' => $reason]) }}</span> @endif
</div>
