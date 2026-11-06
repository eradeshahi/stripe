@php
    use App\Billing\Support\Money;
    $cur = $invoice->currency;
    $m = fn (int $v) => Money::format($v, $cur);
@endphp
<table class="meta" width="100%">
    <tr>
        <td>
            <strong>{{ $account->name }}</strong><br>
            Invoice {{ $invoice->number ?? $invoice->id }}<br>
            @if ($invoice->effective_at) Issued {{ $invoice->effective_at->format('M j, Y') }}<br>@endif
            @if ($invoice->due_date) Due {{ $invoice->due_date->format('M j, Y') }}@endif
        </td>
        <td align="right">
            <strong>Billed to</strong><br>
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
        <tr><th align="left">Description</th><th align="right">Qty</th><th align="right">Amount</th></tr>
    </thead>
    <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td>
                    {{ $line->description }}
                    @if ($line->period_start && $line->period_end)
                        <br><small>{{ $line->period_start->format('M j, Y') }} – {{ $line->period_end->format('M j, Y') }}</small>
                    @endif
                </td>
                <td align="right">{{ $line->quantity }}</td>
                <td align="right">{{ $m($line->chargedAmount()) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals" width="100%" cellspacing="0">
    <tr><td>Subtotal</td><td align="right">{{ $m($invoice->subtotal) }}</td></tr>
    @if ($invoice->total_discount_amount > 0)
        <tr><td>Discount</td><td align="right">-{{ $m($invoice->total_discount_amount) }}</td></tr>
    @endif
    @if ($credited = array_sum(array_column($invoice->total_pretax_credit_amounts ?? [], 'amount')))
        <tr><td>Credits applied</td><td align="right">-{{ $m($credited) }}</td></tr>
    @endif
    @foreach ($invoice->total_taxes ?? [] as $tax)
        @php($rate = $rates[$tax['tax_rate']] ?? null)
        <tr>
            <td>{{ $rate?->display_name ?? 'Tax' }}@if ($rate) ({{ rtrim(rtrim((string) $rate->percentage, '0'), '.') }}%)@endif{{ $tax['inclusive'] ? ' included' : '' }}</td>
            <td align="right">{{ $m($tax['amount']) }}</td>
        </tr>
    @endforeach
    <tr class="strong"><td>Total</td><td align="right">{{ $m($invoice->total) }}</td></tr>
    @if ($invoice->starting_balance !== null && $invoice->ending_balance !== null && $invoice->ending_balance !== $invoice->starting_balance)
        <tr><td>Customer balance applied</td><td align="right">{{ $m($invoice->ending_balance - $invoice->starting_balance) }}</td></tr>
    @endif
    @foreach ($notes as $note)
        <tr><td>Credit note {{ $note->number }}</td><td align="right">-{{ $m($note->total) }}</td></tr>
    @endforeach
    @if ($invoice->amount_paid > 0)
        <tr><td>Paid</td><td align="right">-{{ $m($invoice->amount_paid) }}</td></tr>
    @endif
    <tr class="strong"><td>Amount due</td><td align="right">{{ $m($invoice->amount_remaining) }}</td></tr>
</table>

@if ($invoice->footer)
    <p class="footer">{{ $invoice->footer }}</p>
@endif
