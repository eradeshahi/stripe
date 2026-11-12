@php
    use App\Billing\Support\Locale;
    use App\Billing\Support\Money;
    $m = fn (int $v) => Money::format($v, $note->currency);
    $brand = \App\Billing\Support\Branding::of($account ?? null);
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2933; direction: {{ Locale::dir() }}; }
        table { border-collapse: collapse; } th, td { padding: 6px 0; border-bottom: 1px solid #ccc; }
        @if ($brand->headingColor()) h2 { color: {{ $brand->headingColor() }}; } @endif
        @if ($brand->secondaryColor) .brand-mark { border-bottom: 3px solid {{ $brand->secondaryColor }}; padding-bottom: 8px; } @endif
        @include('localization.dir-css')
    </style>
</head>
<body>
@include('branding.header', ['embed' => true])
<h2>{{ __('Credit note :number', ['number' => $note->number]) }}</h2>
<p>
    {{ $account->name }}<br>
    {{ __('For invoice :number', ['number' => $invoice->number]) }} / {{ $note->customer?->name ?? $invoice->customer_name }}<br>
    @if ($note->status === 'void') {{ __('VOID') }}<br>@endif
    @if ($note->reason) {{ __('Reason: :reason', ['reason' => Locale::value($note->reason, true)]) }}<br>@endif
    @if ($note->memo) {{ $note->memo }}@endif
</p>
<table width="100%">
    <thead><tr><th class="s">{{ __('Description') }}</th><th class="e">{{ __('Qty') }}</th><th class="e">{{ __('Amount') }}</th></tr></thead>
    <tbody>
    @foreach ($note->lines as $line)
        <tr><td class="s">{{ $line->description }}</td><td class="e">{{ Locale::digits($line->quantity) }}</td><td class="e">{{ $m($line->amount) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table width="100%">
    <tr><td class="s">{{ __('Subtotal') }}</td><td class="e">{{ $m($note->subtotal) }}</td></tr>
    @if ($note->discount_amount > 0)<tr><td class="s">{{ __('Discount') }}</td><td class="e">-{{ $m($note->discount_amount) }}</td></tr>@endif
    @if ($credited = array_sum(array_column($note->pretax_credit_amounts ?? [], 'amount')))<tr><td class="s">{{ __('Credits applied') }}</td><td class="e">-{{ $m($credited) }}</td></tr>@endif
    @foreach ($note->total_taxes ?? [] as $tax)
        <tr><td class="s">{{ $rates[$tax['tax_rate']]->display_name ?? __('Tax') }}</td><td class="e">{{ $m($tax['amount']) }}</td></tr>
    @endforeach
    <tr><td class="s"><strong>{{ __('Total credited') }}</strong></td><td class="e"><strong>{{ $m($note->total) }}</strong></td></tr>
</table>
</body>
</html>
