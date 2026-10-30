@php
    use App\Billing\Support\Money;
    $m = fn (int $v) => Money::format($v, $note->currency);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2933; }
        table { border-collapse: collapse; } th, td { padding: 6px 0; border-bottom: 1px solid #ccc; }
    </style>
</head>
<body>
<h2>Credit note {{ $note->number }}</h2>
<p>
    {{ $account->name }}<br>
    For invoice {{ $invoice->number }} / {{ $note->customer?->name ?? $invoice->customer_name }}<br>
    @if ($note->status === 'void') VOID<br>@endif
    @if ($note->reason) Reason: {{ str_replace('_', ' ', $note->reason) }}<br>@endif
    @if ($note->memo) {{ $note->memo }}@endif
</p>
<table width="100%">
    <thead><tr><th align="left">Description</th><th align="right">Qty</th><th align="right">Amount</th></tr></thead>
    <tbody>
    @foreach ($note->lines as $line)
        <tr><td>{{ $line->description }}</td><td align="right">{{ $line->quantity }}</td><td align="right">{{ $m($line->amount) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table width="100%">
    <tr><td>Subtotal</td><td align="right">{{ $m($note->subtotal) }}</td></tr>
    @if ($note->discount_amount > 0)<tr><td>Discount</td><td align="right">-{{ $m($note->discount_amount) }}</td></tr>@endif
    @foreach ($note->total_taxes ?? [] as $tax)
        <tr><td>{{ $rates[$tax['tax_rate']]->display_name ?? 'Tax' }}</td><td align="right">{{ $m($tax['amount']) }}</td></tr>
    @endforeach
    <tr><td><strong>Total credited</strong></td><td align="right"><strong>{{ $m($note->total) }}</strong></td></tr>
</table>
</body>
</html>
