@php
    $user = auth()->user();
    $accounts = $user?->accessibleAccounts() ?? collect();
    $context = app(\App\Billing\Support\BillingContext::class);
    $current = $context->active() ? $context->account() : null;
    $live = $context->livemode();
    $liveLocked = $current && ! $current->live_enabled;
@endphp
@if ($user)
    <div class="flex items-center gap-3 me-3">
        @if ($accounts->count() > 1)
            <form method="POST" action="{{ route('filament.dashboard.context.account') }}">
                @csrf
                <select name="account" onchange="this.form.submit()" class="fi-input rounded-lg border-gray-300 py-1 text-sm dark:bg-gray-900 dark:text-white">
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected($account->id === $current?->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
            </form>
        @elseif ($current)
            <span class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ $current->name }}</span>
        @endif

        <form method="POST" action="{{ route('filament.dashboard.context.mode') }}" class="inline-flex overflow-hidden rounded-lg border border-gray-300 text-xs font-semibold dark:border-gray-700">
            @csrf
            <button type="submit" name="mode" value="test" @class(['px-3 py-1', 'bg-amber-500 text-white' => ! $live, 'text-gray-600 dark:text-gray-300' => $live])>{{ __('Test') }}</button>
            <button type="submit" name="mode" value="live" @disabled($liveLocked) @if ($liveLocked) title="Live mode is locked until your account is approved" @endif @class(['px-3 py-1', 'bg-emerald-600 text-white' => $live, 'text-gray-600 dark:text-gray-300' => ! $live, 'opacity-50 cursor-not-allowed' => $liveLocked])>{{ __('Live') }}{{ $liveLocked ? ' (locked)' : '' }}</button>
        </form>
    </div>
@endif
