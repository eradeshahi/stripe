@extends('checkout.layout')
@section('title', 'Update plan')
@section('content')
@php
    use App\Billing\Support\Money;
    $current = $subscription->items->first();
@endphp
<div class="card">
    @if ($testMode)<div class="banner">Test mode: nothing here is real.</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>Update your plan</h1>
    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/update") }}">
        @csrf
        @foreach ($options as $option)
            @php $price = $option['price']; @endphp
            <label style="display:flex;gap:8px;align-items:center">
                <input type="radio" name="price" value="{{ $price->id }}" style="width:auto" @checked($price->id === $current->price_id) required>
                <span>{{ $price->product->name }} - {{ $price->unit_amount === null ? 'tiered' : Money::format($price->unit_amount, $price->currency) }} every {{ $price->recurring_interval_count > 1 ? $price->recurring_interval_count.' ' : '' }}{{ $price->recurring_interval->value }}{{ $price->recurring_interval_count > 1 ? 's' : '' }}@if ($price->id === $current->price_id) (current)@endif</span>
            </label>
        @endforeach
        @if (collect($options)->contains(fn ($o) => $o['adjustable']))
            <label for="quantity">Quantity</label>
            <input class="qty" id="quantity" type="number" name="quantity" min="1" value="{{ $current->quantity }}">
        @endif
        <div class="row">
            <button class="btn" type="submit">Confirm</button>
            <a class="muted" href="{{ url('/portal') }}">Back</a>
        </div>
    </form>
    @if ($canPromote)
        <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/promotion_code") }}">
            @csrf
            <label for="promotion_code">Promotion code</label>
            <div class="row" style="margin-top:0">
                <input id="promotion_code" name="promotion_code" maxlength="500" autocomplete="off" style="flex:1">
                <button class="btn secondary" type="submit">Apply</button>
            </div>
        </form>
    @endif
</div>
@endsection
