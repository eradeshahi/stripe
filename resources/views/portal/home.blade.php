@extends('checkout.layout')
@section('title', 'Billing - '.$account->name)
@section('content')
@php use App\Billing\Support\Money; @endphp
<div class="card">
    @if ($testMode)<div class="banner">Test mode: nothing here is real.</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if (session('status'))<div class="ok">{{ session('status') }}</div>@endif
    @if ($config->business_profile['headline'] ?? null)<p class="muted">{{ $config->business_profile['headline'] }}</p>@endif
    <h1>{{ $account->name }}</h1>
    <p class="muted">{{ $customer->name }} {{ $customer->email }}</p>
    @if ($canEditCustomer)<a class="btn secondary" href="{{ url('/portal/customer') }}">Update details</a>@endif
    @if ($session->return_url)<a class="muted" href="{{ url('/portal/return') }}">Return to {{ $account->name }}</a>@endif
</div>

<div class="card">
    <h2>Subscriptions</h2>
    @forelse ($subscriptions as $subscription)
        <div style="margin-bottom:20px">
            <strong>{{ $subscription->items->map(fn ($i) => $i->price->product->name.($i->quantity > 1 ? ' x '.$i->quantity : ''))->implode(', ') }}</strong>
            <span class="status">{{ str_replace('_', ' ', $subscription->status->value) }}</span>
            <div class="muted">
                @if ($subscription->cancel_at_period_end || $subscription->cancel_at)
                    Cancels on {{ ($subscription->cancel_at ?? $subscription->current_period_end)->format('M j, Y') }}
                @elseif ($subscription->status->value === 'incomplete')
                    Waiting for the first payment
                @else
                    Renews on {{ $subscription->current_period_end->format('M j, Y') }}
                @endif
            </div>
            <div class="row">
                @if ($canSwitch[$subscription->id] ?? false)<a class="btn secondary" href="{{ url("/portal/subscriptions/{$subscription->id}/update") }}">Update plan</a>@endif
                @if ($portal->canCancel($config, $subscription))<a class="btn secondary" href="{{ url("/portal/subscriptions/{$subscription->id}/cancel") }}">Cancel plan</a>@endif
                @if ($portal->canReactivate($config, $subscription))
                    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/reactivate") }}">@csrf<button class="btn" type="submit">Don't cancel</button></form>
                @endif
            </div>
            @if ($canPromote[$subscription->id] ?? false)
                <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/promotion_code") }}" class="row">
                    @csrf
                    <input name="promotion_code" placeholder="Promotion code" maxlength="500" autocomplete="off" style="flex:1">
                    <button class="btn secondary" type="submit">Apply</button>
                </form>
            @endif
        </div>
    @empty
        <p class="muted">No active subscriptions.</p>
    @endforelse
</div>

@if ($config->featureEnabled('invoice_history'))
<div class="card">
    <h2>Invoices</h2>
    @if ($invoices->isEmpty())
        <p class="muted">No invoices yet.</p>
    @else
        <table>
            <thead><tr><th>Number</th><th>Date</th><th class="num">Amount</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach ($invoices as $invoice)
                <tr>
                    <td>{{ $invoice->number }}</td>
                    <td>{{ ($invoice->finalized_at ?? $invoice->created_at)->format('M j, Y') }}</td>
                    <td class="num">{{ Money::format($invoice->total, $invoice->currency) }}</td>
                    <td><span class="status">{{ $invoice->status->value }}</span></td>
                    <td>
                        @if ($invoice->isOpen() && $invoice->amount_remaining > 0)
                            <form method="post" action="{{ url("/portal/invoices/{$invoice->id}/pay") }}">@csrf<button class="btn" type="submit">Pay now</button></form>
                        @elseif ($invoice->hostedUrl())<a href="{{ $invoice->hostedUrl() }}">View</a>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endif
@endsection
