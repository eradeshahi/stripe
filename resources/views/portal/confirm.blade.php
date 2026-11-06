@extends('checkout.layout')
@section('title', __('Confirm update'))
@section('content')
@php
    use App\Billing\Support\Money;
    $label = fn ($p) => ($p = $p->supportsCurrency($subscription->currency) ? $p->billedIn($subscription->currency) : $p)->product->name.' - '.($p->unit_amount === null ? __('tiered') : Money::format($p->unit_amount, $p->currency)).' '.\App\Billing\Support\Locale::interval($p->recurring_interval->value, $p->recurring_interval_count);
@endphp
<div class="card">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>{{ __('Confirm your update') }}</h1>
    <table>
        <tr><th>{{ __('Current') }}</th><td>{{ $label($current->price) }}@if ($current->quantity > 1) x {{ $current->quantity }}@endif</td></tr>
        <tr>
            <th>{{ __('New') }}</th>
            <td>{{ $label($price ?? $current->price) }}@if (($quantity ?? $current->quantity) > 1) x {{ $quantity ?? $current->quantity }}@endif</td>
        </tr>
        @foreach ($discounts as $discount)
            <tr><th>{{ __('Discount') }}</th><td>{{ $discount }}</td></tr>
        @endforeach
    </table>
    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/update/confirm") }}">
        @csrf
        <div class="row">
            <button class="btn" type="submit">{{ __('Confirm') }}</button>
            <a class="muted" href="{{ url('/portal') }}">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
@endsection
