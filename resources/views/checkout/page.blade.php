@extends('checkout.layout')
@section('title', 'Subscribe to '.$account->name)
@section('content')
@php
    use App\Billing\Support\Money;
    $trialDays = $session->subscription_data['trial_period_days'] ?? null;
    $hasTrial = $trialDays || isset($session->subscription_data['trial_end']);
@endphp
<div class="card">
    @unless ($session->livemode)<div class="banner">Test mode: nothing here is real.</div>@endunless
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if ($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
    <h1>{{ $account->name }}</h1>
    <form method="post" action="{{ $action }}">
        @csrf
        <table>
            <thead><tr><th>Item</th><th>Qty</th><th class="num">Amount</th></tr></thead>
            <tbody>
            @foreach ($session->items as $item)
                <tr>
                    <td>{{ $item->description }}
                        @if ($item->recurring && $item->price)<div class="muted">every {{ $item->price->recurring_interval_count > 1 ? $item->price->recurring_interval_count.' ' : '' }}{{ $item->price->recurring_interval->value }}{{ $item->price->recurring_interval_count > 1 ? 's' : '' }}</div>@else<div class="muted">one-time</div>@endif
                    </td>
                    <td>
                        @if ($item->adjustable_quantity)
                            <input class="qty" type="number" name="quantities[{{ $item->id }}]" min="{{ $item->adjustable_quantity['minimum'] }}" max="{{ $item->adjustable_quantity['maximum'] }}" value="{{ old('quantities.'.$item->id, $item->quantity) }}">
                        @else{{ $item->quantity ?? 'metered' }}@endif
                    </td>
                    <td class="num">{{ $item->quantity === null ? 'Usage based' : Money::format($item->amount_total, $item->currency) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if ($hasTrial)
            <p class="muted">{{ $trialDays ? $trialDays.'-day' : 'Free' }} trial.@if ($session->amount_total <= 0) You will not be charged today.@endif</p>
        @endif
        @if (! $hasTrial || $session->amount_total > 0)
            <p><strong>Total due today: {{ Money::format($session->amount_total, $session->currency) }}</strong></p>
        @endif

        @if ($customer)
            <p class="muted">Billing email: {{ $customer->email }}</p>
        @elseif ($session->customer_email)
            <p class="muted">Billing email: {{ $session->customer_email }}</p>
        @else
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="800">
        @endif
        @unless ($customer)
            <label for="name">Name (optional)</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" maxlength="255">
        @endunless

        @if ($session->billing_address_collection === 'required')
            <label>Address line 1</label><input name="address[line1]" value="{{ old('address.line1') }}" required>
            <label>Address line 2</label><input name="address[line2]" value="{{ old('address.line2') }}">
            <label>City</label><input name="address[city]" value="{{ old('address.city') }}" required>
            <label>State / region</label><input name="address[state]" value="{{ old('address.state') }}">
            <label>Postal code</label><input name="address[postal_code]" value="{{ old('address.postal_code') }}">
            <label>Country (2-letter code)</label><input name="address[country]" value="{{ old('address.country') }}" maxlength="2" required>
        @endif

        @if ($session->allow_promotion_codes)
            <label for="promotion_code">Promotion code</label>
            <input id="promotion_code" name="promotion_code" value="{{ old('promotion_code') }}" maxlength="100" autocomplete="off">
        @endif

        <div class="row">
            <button class="btn" type="submit">Subscribe</button>
            @if ($session->cancel_url)<a class="muted" href="{{ $session->cancel_url }}">Back to {{ $account->name }}</a>@endif
        </div>
    </form>
</div>
@endsection
