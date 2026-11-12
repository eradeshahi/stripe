@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Quote :number from :name', ['number' => $quote->number ?? '', 'name' => $account->name]) }}</title>
    @include('localization.styles')
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2933; margin: 0; padding: 24px 16px; }
        .card { max-width: 720px; margin: 0 auto; background: #fff; border-radius: 8px; padding: 32px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .banner { background: #fff3cd; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .error { background: #fde2e1; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .ok { background: #d1f2d9; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .status { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 13px; background: #e4e7eb; text-transform: capitalize; }
        .status.accepted { background: #d1f2d9; } .status.open { background: #dbe9ff; }
        table { border-collapse: collapse; } .meta td { vertical-align: top; padding-bottom: 16px; }
        .lines th, .lines td { padding: 8px 0; border-bottom: 1px solid #e4e7eb; } .totals td { padding: 6px 0; }
        .totals { margin-top: 16px; } .strong td { font-weight: 600; border-top: 1px solid #e4e7eb; }
        .actions { margin-top: 24px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
        .btn { background: #1d4ed8; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: 15px; cursor: pointer; text-decoration: none; }
        .btn.secondary { background: #e4e7eb; color: #1f2933; } .footer { color: #52606d; font-size: 14px; margin-top: 24px; }
        {{ $brand->css() }}
        @include('localization.dir-css')
    </style>
</head>
<body>
<div class="card">
    @include('branding.header')
    @if ($testMode)<div class="banner">{{ __('Test mode: this quote is not real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <p><span class="status {{ $quote->status }}">{{ \App\Billing\Support\Locale::value($quote->status) }}</span></p>
    @include('hosted._quote_body')
    <div class="actions">
        @if ($quote->status === 'open')
            <form method="post" action="{{ url("/q/{$quote->hosted_token}/accept") }}">@csrf<button class="btn" type="submit">{{ __('Accept quote') }}</button></form>
        @elseif ($quote->status === 'accepted')
            <div class="ok">{{ __('Accepted :date. Thank you.', ['date' => \App\Billing\Support\LocalDate::format($quote->accepted_at)]) }}</div>
            @if ($invoiceUrl)<a class="btn" href="{{ $invoiceUrl }}">{{ __('View invoice') }}</a>@endif
        @endif
        <a class="btn secondary" href="{{ $quote->pdfUrl() }}">{{ __('Download PDF') }}</a>
    </div>
</div>
</body>
</html>
