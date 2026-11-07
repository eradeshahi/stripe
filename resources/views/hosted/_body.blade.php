@php
    use App\Billing\Support\LocalDate;
    use App\Billing\Support\Locale;
    use App\Billing\Support\Money;
    $cur = $invoice->currency;
    $m = fn (int $v) => Money::format($v, $cur);
@endphp
<table class="meta" width="100%">
    <tr>
        <td class="s">
            <strong>{{ $account->name }}</strong><br>
            {{ __('Invoice :number', ['number' => $invoice->number ?? $invoice->id]) }}<br>
            @if ($invoice->effective_at) {{ __('Issued :date', ['date' => LocalDate::date($invoice->effective_at)]) }}<br>@endif
            @if ($invoice->due_date) {{ __('Due :date', ['date' => LocalDate::date($invoice->due_date)]) }}@endif
        </td>
        <td class="e">
            <strong>{{ __('Billed to') }}</strong><br>
            {{ $invoice->customer_name ?? $invoice->customer?->name }}<br>
            {{ $invoice->customer_email ?? $invoice->customer?->email }}
        </td>
    </tr>
</table>

@if ($invoice->description)
    <p>{{ $invoice->description }}</p>
@endif

<table class="lines" width="100%" cellspacing="0">
    <thead>
        <tr><th class="s">{{ __('Description') }}</th><th class="e">{{ __('Qty') }}</th><th class="e">{{ __('Amount') }}</th></tr>
    </thead>
    <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td class="s">
                    {{ $line->description }}
                    @if ($line->period_start && $line->period_end)
                        <br><small>{{ LocalDate::date($line->period_start) }} – {{ LocalDate::date($line->period_end) }}</small>
                    @endif
                </td>
                <td class="e">{{ Locale::digits($line->quantity) }}</td>
                <td class="e">{{ $m($line->chargedAmount()) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals" width="100%" cellspacing="0">
    <tr><td class="s">{{ __('Subtotal') }}</td><td class="e">{{ $m($invoice->subtotal) }}</td></tr>
    @if ($invoice->total_discount_amount > 0)
        <tr><td class="s">{{ __('Discount') }}</td><td class="e">-{{ $m($invoice->total_discount_amount) }}</td></tr>
    @endif
    @if ($credited = array_sum(array_column($invoice->total_pretax_credit_amounts ?? [], 'amount')))
        <tr><td class="s">{{ __('Credits applied') }}</td><td class="e">-{{ $m($credited) }}</td></tr>
    @endif
    @foreach ($invoice->total_taxes ?? [] as $tax)
        @php($rate = $rates[$tax['tax_rate']] ?? null)
        <tr>
            <td class="s">{{ $rate?->display_name ?? __('Tax') }}@if ($rate) ({{ Locale::digits(rtrim(rtrim((string) $rate->percentage, '0'), '.')) }}%)@endif{{ $tax['inclusive'] ? ' '.__('included') : '' }}</td>
            <td class="e">{{ $m($tax['amount']) }}</td>
        </tr>
    @endforeach
    <tr class="strong"><td class="s">{{ __('Total') }}</td><td class="e">{{ $m($invoice->total) }}</td></tr>
    @if ($invoice->starting_balance !== null && $invoice->ending_balance !== null && $invoice->ending_balance !== $invoice->starting_balance)
        <tr><td class="s">{{ __('Customer balance applied') }}</td><td class="e">{{ $m($invoice->ending_balance - $invoice->starting_balance) }}</td></tr>
    @endif
    @foreach ($notes as $note)
        <tr><td class="s">@if ($note->hosted_token)<a href="{{ $note->hostedUrl() }}">{{ __('Credit note :number', ['number' => $note->number]) }}</a>@else{{ __('Credit note :number', ['number' => $note->number]) }}@endif</td><td class="e">-{{ $m($note->total) }}</td></tr>
    @endforeach
    @if ($invoice->amount_paid > 0)
        <tr><td class="s">{{ __('Paid') }}</td><td class="e">-{{ $m($invoice->amount_paid) }}</td></tr>
    @endif
    <tr class="strong"><td class="s">{{ __('Amount due') }}</td><td class="e">{{ $m($invoice->amount_remaining) }}</td></tr>
</table>

@if ($invoice->footer)
    <p class="footer">{{ $invoice->footer }}</p>
@endif
