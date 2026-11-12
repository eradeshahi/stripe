@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2933; direction: {{ \App\Billing\Support\Locale::dir() }}; }
        table { border-collapse: collapse; } .meta td { vertical-align: top; padding-bottom: 16px; }
        .lines th, .lines td { padding: 6px 0; border-bottom: 1px solid #ccc; } .totals td { padding: 4px 0; }
        .totals { margin-top: 12px; } .strong td { font-weight: bold; border-top: 1px solid #999; } .footer { margin-top: 20px; color: #555; }
        @if ($brand->headingColor()) h2 { color: {{ $brand->headingColor() }}; } @endif
        @if ($brand->secondaryColor) .brand-mark { border-bottom: 3px solid {{ $brand->secondaryColor }}; padding-bottom: 8px; } @endif
        @include('localization.dir-css')
    </style>
</head>
<body>
@include('branding.header', ['embed' => true])
@if ($testMode)<p><strong>{{ __('TEST MODE') }}</strong></p>@endif
<h2>{{ __('Invoice') }}</h2>
<p>{{ __('Status: :status', ['status' => \App\Billing\Support\Locale::isPersian() ? \App\Billing\Support\Locale::value($invoice->status) : strtoupper($invoice->status->value)]) }}</p>
@if ($invoice->customer && $invoice->customer->taxIds->isNotEmpty())
    <p>@foreach ($invoice->customer->taxIds as $taxId){{ strtoupper(str_replace('_', ' ', $taxId->type)) }}: {{ $taxId->value }}<br>@endforeach</p>
@endif
@include('hosted._body')
</body>
</html>
