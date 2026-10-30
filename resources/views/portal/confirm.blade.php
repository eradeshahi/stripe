@extends('checkout.layout')
@section('title', 'Confirm update')
@section('content')
@php
    use App\Billing\Support\Money;
    $label = fn ($p) => $p->product->name.' - '.($p->unit_amount === null ? 'tiered' : Money::format($p->unit_amount, $p->currency)).' every '.($p->recurring_interval_count > 1 ? $p->recurring_interval_count.' ' : '').$p->recurring_interval->value.($p->recurring_interval_count > 1 ? 's' : '');
@endphp
<div class="card">
    @if ($testMode)<div class="banner">Test mode: nothing here is real.</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>Confirm your update</h1>
    <table>
        <tr><th>Current</th><td>{{ $label($current->price) }}@if ($current->quantity > 1) x {{ $current->quantity }}@endif</td></tr>
        <tr>
            <th>New</th>
            <td>{{ $label($price ?? $current->price) }}@if (($quantity ?? $current->quantity) > 1) x {{ $quantity ?? $current->quantity }}@endif</td>
        </tr>
        @foreach ($discounts as $discount)
            <tr><th>Discount</th><td>{{ $discount }}</td></tr>
        @endforeach
    </table>
    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/update/confirm") }}">
        @csrf
        <div class="row">
            <button class="btn" type="submit">Confirm</button>
            <a class="muted" href="{{ url('/portal') }}">Cancel</a>
        </div>
    </form>
</div>
@endsection
