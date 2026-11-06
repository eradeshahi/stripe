@php
    use App\Billing\Support\LocalDate;
    use App\Billing\Support\Locale;
    use App\Billing\Support\Money;
    $cur = $quote->currency;
    $m = fn (int $v) => Money::format($v, $cur);
    $computed = $quote->computed ?? [];
    $upfront = $computed['upfront'] ?? null;
    $recurring = $computed['recurring'] ?? null;
    $every = fn (array $r) => Locale::interval($r['interval'], $r['interval_count']);
    $data = $quote->subscription_data ?? [];
@endphp
<table class="meta" width="100%">
    <tr>
        <td class="s">
            <strong>{{ $account->name }}</strong><br>
            {{ __('Quote :number', ['number' => $quote->number ?? $quote->id]) }}<br>
            @if ($quote->finalized_at) {{ __('Issued :date', ['date' => LocalDate::format($quote->finalized_at)]) }}<br>@endif
            {{ __('Valid until :date', ['date' => LocalDate::format($quote->expires_at)]) }}
        </td>
        <td class="e">
            <strong>{{ __('Prepared for') }}</strong><br>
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
        <tr><th class="s">{{ __('Description') }}</th><th class="e">{{ __('Qty') }}</th><th class="e">{{ __('Amount') }}</th></tr>
    </thead>
    <tbody>
        @foreach ($quote->lineItems as $line)
            <tr>
                <td>{{ $line->description }}@if ($line->recurring)<br><small>{{ __('Recurring') }}</small>@endif</td>
                <td class="e">{{ isset($line->quantity) ? Locale::digits($line->quantity) : '-' }}</td>
                <td class="e">{{ $m($line->amount_subtotal) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals" width="100%" cellspacing="0">
    <tr><td>{{ __('Subtotal') }}</td><td class="e">{{ $m($quote->amount_subtotal) }}</td></tr>
    @if ($quote->amount_discount > 0)
        <tr><td>{{ __('Discount') }}</td><td class="e">-{{ $m($quote->amount_discount) }}</td></tr>
    @endif
    @if ($quote->amount_tax > 0)
        <tr><td>{{ __('Tax') }}</td><td class="e">{{ $m($quote->amount_tax) }}</td></tr>
    @endif
    <tr class="strong"><td>{{ __('Total') }}</td><td class="e">{{ $m($quote->amount_total) }}</td></tr>
    @if ($upfront)
        <tr><td>{{ __('Due on acceptance') }}</td><td class="e">{{ $m($upfront['amount_total']) }}</td></tr>
    @endif
    @if ($recurring)
        <tr><td>{{ __('Then, :interval', ['interval' => $every($recurring)]) }}</td><td class="e">{{ $m($recurring['amount_total']) }}</td></tr>
    @endif
</table>

@if (! empty($data['trial_period_days']))
    <p>{{ __('Includes a :days-day free trial.', ['days' => Locale::digits($data['trial_period_days'])]) }}</p>
@elseif (! empty($data['effective_date']))
    <p>{{ __('The subscription starts on :date.', ['date' => LocalDate::format((int) $data['effective_date'])]) }}</p>
@endif

@if ($quote->footer)
    <p class="footer">{{ $quote->footer }}</p>
@endif
