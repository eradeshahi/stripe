@extends('checkout.layout')
@section('title', 'Waiting for payment')
@section('head')<meta http-equiv="refresh" content="5">@endsection
@section('content')
<div class="card">
    @unless ($session->livemode)<div class="banner">Test mode: nothing here is real.</div>@endunless
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>Waiting for your payment</h1>
    <p class="muted">Your subscription with {{ $account->name }} will start as soon as the payment of {{ \App\Billing\Support\Money::format($session->amount_total, $session->currency) }} is confirmed. This page refreshes automatically.</p>
    @if ($canPay)
        <form method="post" action="{{ $payUrl }}">@csrf<button class="btn" type="submit">Continue to payment</button></form>
    @endif
</div>
@endsection
