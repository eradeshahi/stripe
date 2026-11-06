@php
    use App\Billing\Support\Money;
    $cur = $quote->currency;
    $m = fn (int $v) => Money::format($v, $cur);
    $computed = $quote->computed ?? [];
    $upfront = $computed['upfront'] ?? null;
    $recurring = $computed['recurring'] ?? null;
    $every = fn (array $r) => ($r['interval_count'] > 1 ? 'every '.$r['interval_count'].' '.$r['interval'].'s' : 'per '.$r['interval']);
    $data = $quote->subscription_data ?? [];
@endphp
<table class="meta" width="100%">
    <tr>
        <td>
            <strong>{{ $account->name }}</strong><br>
            Quote {{ $quote->number ?? $quote->id }}<br>
            @if ($quote->finalized_at) Issued {{ $quote->finalized_at->format('M j, Y') }}<br>@endif
            Valid until {{ $quote->expires_at->format('M j, Y') }}
        </td>
        <td align="right">
            <strong>Prepared for</strong><br>
            {{ $quote->customer?->name ?? $quote->customer?->business_name }}<br>
            {{ $quote->customer?->email }}
        </td>
    </tr>
</table>

@if ($quote->header)
    <h3>{{ $quote->header }}</h3>
@endif
@if ($quote->description)
    <p>{{ $quote->description }}</p>
@endif

<table class="lines" width="100%" cellspacing="0">
    <thead>
        <tr><th align="left">Description</th><th align="right">Qty</th><th align="right">Amount</th></tr>
    </thead>
    <tbody>
        @foreach ($quote->lineItems as $line)
            <tr>
                <td>{{ $line->description }}@if ($line->recurring)<br><small>Recurring</small>@endif</td>
                <td align="right">{{ $line->quantity ?? '-' }}</td>
                <td align="right">{{ $m($line->amount_subtotal) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals" width="100%" cellspacing="0">
    <tr><td>Subtotal</td><td align="right">{{ $m($quote->amount_subtotal) }}</td></tr>
    @if ($quote->amount_discount > 0)
        <tr><td>Discount</td><td align="right">-{{ $m($quote->amount_discount) }}</td></tr>
    @endif
    @if ($quote->amount_tax > 0)
        <tr><td>Tax</td><td align="right">{{ $m($quote->amount_tax) }}</td></tr>
    @endif
    <tr class="strong"><td>Total</td><td align="right">{{ $m($quote->amount_total) }}</td></tr>
    @if ($upfront)
        <tr><td>Due on acceptance</td><td align="right">{{ $m($upfront['amount_total']) }}</td></tr>
    @endif
    @if ($recurring)
        <tr><td>Then, {{ $every($recurring) }}</td><td align="right">{{ $m($recurring['amount_total']) }}</td></tr>
    @endif
</table>

@if (! empty($data['trial_period_days']))
    <p>Includes a {{ $data['trial_period_days'] }}-day free trial.</p>
@elseif (! empty($data['effective_date']))
    <p>The subscription starts on {{ \Carbon\CarbonImmutable::createFromTimestampUTC((int) $data['effective_date'])->format('M j, Y') }}.</p>
@endif

@if ($quote->footer)
    <p class="footer">{{ $quote->footer }}</p>
@endif
