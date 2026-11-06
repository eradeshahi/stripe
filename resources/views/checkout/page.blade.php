@extends('checkout.layout')
@section('title', $session->mode === 'payment' ? __('Pay :name', ['name' => $account->name]) : __('Subscribe to :name', ['name' => $account->name]))
@section('content')
@php
    use App\Billing\Support\Money;
    $trialDays = $session->subscription_data['trial_period_days'] ?? null;
    $hasTrial = $trialDays || isset($session->subscription_data['trial_end']);
@endphp
<div class="card">
    @unless ($session->livemode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endunless
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if ($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
    <h1>{{ $account->name }}</h1>
    <form method="post" action="{{ $action }}">
        @csrf
        <table>
            <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Qty') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
            <tbody>
            @foreach ($session->items as $item)
                <tr>
                    <td>{{ $item->description }}
                        @if ($item->recurring && $item->price)<div class="muted">{{ \App\Billing\Support\Locale::interval($item->price->recurring_interval->value, $item->price->recurring_interval_count) }}</div>@else<div class="muted">{{ __('one-time') }}</div>@endif
                    </td>
                    <td>
                        @if ($item->adjustable_quantity)
                            <input class="qty" type="number" name="quantities[{{ $item->id }}]" min="{{ $item->adjustable_quantity['minimum'] }}" max="{{ $item->adjustable_quantity['maximum'] }}" value="{{ old('quantities.'.$item->id, $item->quantity) }}">
                        @else{{ $item->quantity === null ? __('metered') : \App\Billing\Support\Locale::digits($item->quantity) }}@endif
                    </td>
                    <td class="num">{{ $item->quantity === null ? __('Usage based') : Money::format($item->amount_total, $item->currency) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if ($hasTrial)
            <p class="muted">{{ $trialDays ? __(':days-day trial.', ['days' => \App\Billing\Support\Locale::digits($trialDays)]) : __('Free trial.') }}@if ($session->amount_total <= 0) {{ __('You will not be charged today.') }}@endif</p>
        @endif
        @if (! $hasTrial || $session->amount_total > 0)
            <p><strong>{{ __('Total due today: :amount', ['amount' => Money::format($session->amount_total, $session->currency)]) }}</strong></p>
        @endif

        @if ($customer)
            <p class="muted">{{ __('Billing email: :email', ['email' => $customer->email]) }}</p>
        @elseif ($session->customer_email)
            <p class="muted">{{ __('Billing email: :email', ['email' => $session->customer_email]) }}</p>
        @else
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="800">
        @endif
        @unless ($customer)
            <label for="name">{{ __('Name (optional)') }}</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" maxlength="255">
        @endunless

        @if ($session->billing_address_collection === 'required')
            <label>{{ __('Address line 1') }}</label><input name="address[line1]" value="{{ old('address.line1') }}" required>
            <label>{{ __('Address line 2') }}</label><input name="address[line2]" value="{{ old('address.line2') }}">
            <label>{{ __('City') }}</label><input name="address[city]" value="{{ old('address.city') }}" required>
            <label>{{ __('State / region') }}</label><input name="address[state]" value="{{ old('address.state') }}">
            <label>{{ __('Postal code') }}</label><input name="address[postal_code]" value="{{ old('address.postal_code') }}">
            <label>{{ __('Country (2-letter code)') }}</label><input name="address[country]" value="{{ old('address.country') }}" maxlength="2" required>
        @endif

        @if ($session->allow_promotion_codes)
            <label for="promotion_code">{{ __('Promotion code') }}</label>
            <input id="promotion_code" name="promotion_code" value="{{ old('promotion_code') }}" maxlength="100" autocomplete="off">
        @endif

        @include('checkout._gateways')

        <div class="row">
            <button class="btn" type="submit">{{ $session->mode === 'payment' ? __('Pay now') : __('Subscribe') }}</button>
            @if ($session->cancel_url)<a class="muted" href="{{ $session->cancel_url }}">{{ __('Back to :name', ['name' => $account->name]) }}</a>@endif
        </div>
    </form>
</div>
@endsection
