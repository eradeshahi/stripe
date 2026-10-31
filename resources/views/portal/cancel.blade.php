@extends('checkout.layout')
@section('title', __('Cancel plan'))
@section('content')
<div class="card">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>{{ __('Cancel your plan') }}</h1>
    <p class="muted">
        @if ($settings['mode'] === 'immediately'){{ __('Your subscription will end immediately.') }}
        @else {{ __('Your subscription stays active until :date.', ['date' => \App\Billing\Support\LocalDate::date($subscription->current_period_end)]) }}@endif
    </p>
    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/cancel") }}">
        @csrf
        @if ($settings['cancellation_reason']['enabled'] ?? false)
            <label for="feedback">{{ __('Why are you canceling?') }}</label>
            <select id="feedback" name="feedback">
                <option value="">{{ __('Choose a reason') }}</option>
                @foreach ($settings['cancellation_reason']['options'] as $option)<option value="{{ $option }}">{{ ucfirst(\App\Billing\Support\Locale::value($option, true)) }}</option>@endforeach
            </select>
        @endif
        <label for="comment">{{ __('Anything else you want to tell us? (optional)') }}</label>
        <textarea id="comment" name="comment" rows="3" maxlength="5000"></textarea>
        <div class="row">
            <button class="btn danger" type="submit">{{ __('Cancel plan') }}</button>
            <a class="muted" href="{{ url('/portal') }}">{{ __('Keep my plan') }}</a>
        </div>
    </form>
</div>
@endsection
