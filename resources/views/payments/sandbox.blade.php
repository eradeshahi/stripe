@extends('checkout.layout')

@section('title', __('Sandbox payment'))

@section('content')
<div class="card">
    <div class="banner">{{ __('Test mode: this is a simulated payment page. No gateway is contacted and no money moves.') }}</div>

    <h1 style="margin-top:0">{{ \App\Billing\Support\Money::format($payment->amount, $payment->currency) }}</h1>
    <p class="muted">{{ $account->name }}@if ($invoice?->number) · {{ __('Invoice :number', ['number' => $invoice->number]) }}@endif</p>

    @if (! $open)
        <p class="ok">{{ __('This payment is already finished.') }}</p>
        <div class="row"><a class="btn" href="{{ route('payments.return', $token) }}">{{ __('Continue') }}</a></div>
    @else
        @if ($errors->any())
            <div class="error">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ url('/sandbox/pay/'.$token) }}">
            @csrf
            <label for="card">{{ __('Test card number') }}</label>
            <input id="card" name="card" inputmode="numeric" autocomplete="off" value="{{ old('card', \App\Billing\Payments\Providers\SandboxProvider::SUCCESS) }}">
            <div class="row">
                <button class="btn" type="submit" name="action" value="pay">{{ __('Pay') }}</button>
                <button class="btn secondary" type="submit" name="action" value="cancel">{{ __('Cancel payment') }}</button>
            </div>
        </form>

        <h3>{{ __('Test cards') }}</h3>
        <table>
            <tr><th>{{ __('Card number') }}</th><th>{{ __('This payment') }}</th><th>{{ __('Later automatic charges') }}</th></tr>
            @foreach ($cards as $number => [$now, $later])
                <tr>
                    <td dir="ltr"><code>{{ trim(chunk_split($number, 4, ' ')) }}</code></td>
                    <td>{{ $now ? __('Declined: :code', ['code' => $now[0]]) : __('Approved') }}</td>
                    <td>{{ $later ? __('Declined: :code', ['code' => $later[0]]) : __('Approved') }}</td>
                </tr>
            @endforeach
        </table>
        <p class="muted">{{ __('"Cancel payment" acts as a customer who gives up at the gateway. A card approved here is saved for renewals when the merchant collects automatically.') }}</p>
    @endif
</div>
@endsection
