@php
    use App\Billing\Support\LocalDate;
    use App\Billing\Support\Locale;
    use App\Billing\Support\Money;
    $m = fn (int $v) => Money::format($v, $note->currency);
@endphp
@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Credit note :number from :name', ['number' => $note->number ?? '', 'name' => $account->name]) }}</title>
    @include('localization.styles')
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2933; margin: 0; padding: 24px 16px; }
        .card { max-width: 720px; margin: 0 auto; background: #fff; border-radius: 8px; padding: 32px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .banner { background: #fff3cd; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .status { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 13px; background: #d1f2d9; text-transform: capitalize; }
        .status.void { background: #e4e7eb; }
        table { border-collapse: collapse; } .meta td { vertical-align: top; padding-bottom: 16px; }
        .lines th, .lines td { padding: 8px 0; border-bottom: 1px solid #e4e7eb; } .totals td { padding: 6px 0; }
        .totals { margin-top: 16px; } .strong td { font-weight: 600; border-top: 1px solid #e4e7eb; }
        .actions { margin-top: 24px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
        .btn { background: #1d4ed8; color: #fff; border-radius: 6px; padding: 10px 18px; font-size: 15px; text-decoration: none; }
        .btn.secondary { background: #e4e7eb; color: #1f2933; }
        {{ $brand->css() }}
        @include('localization.dir-css')
    </style>
</head>
<body>
<div class="card">
    @include('branding.header')
    @if ($testMode)<div class="banner">{{ __('Test mode: this credit note is not real.') }}</div>@endif
    <p><span class="status {{ $note->status }}">{{ Locale::value($note->status) }}</span></p>
    <table class="meta" width="100%">
        <tr>
            <td class="s">
                <strong>{{ $account->name }}</strong><br>
                {{ __('Credit note :number', ['number' => $note->number ?? $note->id]) }}<br>
                @if ($note->effective_at) {{ __('Issued :date', ['date' => LocalDate::date($note->effective_at)]) }}<br>@endif
                @if ($invoice?->number) {{ __('For invoice :number', ['number' => $invoice->number]) }}@endif
            </td>
            <td class="e">
                <strong>{{ __('Billed to') }}</strong><br>
                {{ $note->customer?->name ?? $invoice?->customer_name }}<br>
                {{ $note->customer?->email ?? $invoice?->customer_email }}
            </td>
        </tr>
    </table>
    @if ($note->reason)<p>{{ __('Reason: :reason', ['reason' => Locale::value($note->reason, true)]) }}</p>@endif
    @if ($note->memo)<p>{{ $note->memo }}</p>@endif
    <table class="lines" width="100%" cellspacing="0">
        <thead><tr><th class="s">{{ __('Description') }}</th><th class="e">{{ __('Qty') }}</th><th class="e">{{ __('Amount') }}</th></tr></thead>
        <tbody>
        @foreach ($note->lines as $line)
            <tr><td class="s">{{ $line->description }}</td><td class="e">{{ Locale::digits($line->quantity) }}</td><td class="e">{{ $m($line->amount) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <table class="totals" width="100%" cellspacing="0">
        <tr><td class="s">{{ __('Subtotal') }}</td><td class="e">{{ $m($note->subtotal) }}</td></tr>
        @if ($note->discount_amount > 0)<tr><td class="s">{{ __('Discount') }}</td><td class="e">-{{ $m($note->discount_amount) }}</td></tr>@endif
        @if ($credited = array_sum(array_column($note->pretax_credit_amounts ?? [], 'amount')))<tr><td class="s">{{ __('Credits applied') }}</td><td class="e">-{{ $m($credited) }}</td></tr>@endif
        @foreach ($note->total_taxes ?? [] as $tax)
            <tr><td class="s">{{ $rates[$tax['tax_rate']]->display_name ?? __('Tax') }}{{ $tax['inclusive'] ? ' '.__('included') : '' }}</td><td class="e">{{ $m($tax['amount']) }}</td></tr>
        @endforeach
        <tr class="strong"><td class="s">{{ __('Total credited') }}</td><td class="e">{{ $m($note->total) }}</td></tr>
    </table>
    <div class="actions">
        @if ($invoiceUrl)<a class="btn secondary" href="{{ $invoiceUrl }}">{{ __('View invoice') }}</a>@endif
        <a class="btn" href="{{ $pdfUrl }}">{{ __('Download PDF') }}</a>
    </div>
</div>
</body>
</html>
