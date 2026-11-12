@extends('checkout.layout')
@section('title', __('Billing').' - '.$account->name)
@section('content')
@php use App\Billing\Support\Money; @endphp
<div class="card">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if (session('status'))<div class="ok">{{ session('status') }}</div>@endif
    @if ($config->business_profile['headline'] ?? null)<p class="muted">{{ $config->business_profile['headline'] }}</p>@endif
    <h1>{{ $account->name }}</h1>
    <p class="muted">{{ $customer->name }} {{ $customer->email }}</p>
    @if ($canEditCustomer)<a class="btn secondary" href="{{ url('/portal/customer') }}">{{ __('Update details') }}</a>@endif
    @if ($session->return_url)<a class="muted" href="{{ url('/portal/return') }}">{{ __('Return to :name', ['name' => $account->name]) }}</a>@endif
</div>

<div class="card">
    <h2>{{ __('Subscriptions') }}</h2>
    @forelse ($subscriptions as $subscription)
        <div style="margin-bottom:20px">
            <strong>{{ $subscription->items->map(fn ($i) => $i->price->product->name.($i->quantity > 1 ? ' x '.\App\Billing\Support\Locale::digits($i->quantity) : ''))->implode(', ') }}</strong>
            <span class="status">{{ \App\Billing\Support\Locale::value($subscription->status, true) }}</span>
            <div class="muted">
                @if ($subscription->cancel_at_period_end || $subscription->cancel_at)
                    {{ __('Cancels on :date', ['date' => \App\Billing\Support\LocalDate::date($subscription->cancel_at ?? $subscription->current_period_end)]) }}
                @elseif ($subscription->status->value === 'incomplete')
                    {{ __('Waiting for the first payment') }}
                @else
                    {{ __('Renews on :date', ['date' => \App\Billing\Support\LocalDate::date($subscription->current_period_end)]) }}
                @endif
            </div>
            <div class="row">
                @if ($canSwitch[$subscription->id] ?? false)<a class="btn secondary" href="{{ url("/portal/subscriptions/{$subscription->id}/update") }}">{{ __('Update plan') }}</a>@endif
                @if ($portal->canCancel($config, $subscription))<a class="btn secondary" href="{{ url("/portal/subscriptions/{$subscription->id}/cancel") }}">{{ __('Cancel plan') }}</a>@endif
                @if ($portal->canReactivate($config, $subscription))
                    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/reactivate") }}">@csrf<button class="btn" type="submit">{{ __("Don't cancel") }}</button></form>
                @endif
            </div>
            @if ($canPromote[$subscription->id] ?? false)
                <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/promotion_code") }}" class="row">
                    @csrf
                    <input name="promotion_code" placeholder="{{ __('Promotion code') }}" maxlength="500" autocomplete="off" style="flex:1">
                    <button class="btn secondary" type="submit">{{ __('Apply') }}</button>
                </form>
            @endif
        </div>
    @empty
        <p class="muted">{{ __('No active subscriptions.') }}</p>
    @endforelse
</div>

@if ($paymentMethods->isNotEmpty() || $canAddMethod)
<div class="card">
    <h2>Payment methods</h2>
    @php $defaultMethod = $customer->invoiceSettings()['default_payment_method']; @endphp
    @foreach ($paymentMethods as $method)
        <div class="row" style="margin-bottom:10px">
            <div style="flex:1">
                {{ $method->label() }}
                @if ($method->type === 'card' && $method->card)<span class="muted">expires {{ sprintf('%02d', $method->card['exp_month']) }}/{{ $method->card['exp_year'] }}</span>@endif
                @if ($method->id === $defaultMethod)<span class="status">default</span>@endif
            </div>
            @if ($canSetDefaultMethod && $method->id !== $defaultMethod)
                <form method="post" action="{{ url("/portal/payment_methods/{$method->id}/default") }}">@csrf<button class="btn secondary" type="submit">Make default</button></form>
            @endif
        </div>
    @endforeach
    @if ($canAddMethod)
        <form method="post" action="{{ url('/portal/payment_methods/setup') }}">@csrf<button class="btn secondary" type="submit">{{ __('Add a card') }}</button></form>
    @endif
</div>
@endif

@if ($config->featureEnabled('invoice_history'))
<div class="card">
    <h2>{{ __('Invoices') }}</h2>
    @if ($invoices->isEmpty())
        <p class="muted">{{ __('No invoices yet.') }}</p>
    @else
        <table>
            <thead><tr><th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th class="num">{{ __('Amount') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($invoices as $invoice)
                <tr>
                    <td>{{ $invoice->number }}</td>
                    <td>{{ \App\Billing\Support\LocalDate::date($invoice->finalized_at ?? $invoice->created_at) }}</td>
                    <td class="num">{{ Money::format($invoice->total, $invoice->currency) }}</td>
                    <td><span class="status">{{ \App\Billing\Support\Locale::value($invoice->status) }}</span></td>
                    <td>
                        @if ($portal->canPayOnline($invoice))
                            <form method="post" action="{{ url("/portal/invoices/{$invoice->id}/pay") }}">@csrf<button class="btn" type="submit">{{ __('Pay now') }}</button></form>
                        @else
                            @if ($invoice->isOpen() && $invoice->amount_remaining > 0)<span class="muted">{{ __('Pay through :name', ['name' => $account->name]) }}</span>@endif
                            @if ($invoice->hostedUrl())<a href="{{ $invoice->hostedUrl() }}">{{ __('View') }}</a>@endif
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endif
@endsection
