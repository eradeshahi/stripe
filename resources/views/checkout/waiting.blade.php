@extends('checkout.layout')
@section('title', __('Waiting for payment'))
@section('head')<meta http-equiv="refresh" content="5">@endsection
@section('content')
<div class="card">
    @unless ($session->livemode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endunless
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>{{ __('Waiting for your payment') }}</h1>
    <p class="muted">{{ __('Your subscription with :name will start as soon as the payment of :amount is confirmed. This page refreshes automatically.', ['name' => $account->name, 'amount' => \App\Billing\Support\Money::format($session->amount_total, $session->currency)]) }}</p>
    @if ($canPay)
        <form method="post" action="{{ $payUrl }}">@csrf<button class="btn" type="submit">{{ __('Continue to payment') }}</button></form>
    @endif
</div>
@endsection
