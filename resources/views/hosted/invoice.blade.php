@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Invoice :number from :name', ['number' => $invoice->number ?? '', 'name' => $account->name]) }}</title>
    @include('localization.styles')
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2933; margin: 0; padding: 24px 16px; }
        .card { max-width: 720px; margin: 0 auto; background: #fff; border-radius: 8px; padding: 32px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .banner { background: #fff3cd; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .error { background: #fde2e1; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .status { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 13px; background: #e4e7eb; text-transform: capitalize; }
        .status.paid { background: #d1f2d9; } .status.open { background: #dbe9ff; } .status.void, .status.uncollectible { background: #e4e7eb; }
        table { border-collapse: collapse; } .meta td { vertical-align: top; padding-bottom: 16px; }
        .lines th, .lines td { padding: 8px 0; border-bottom: 1px solid #e4e7eb; } .totals td { padding: 6px 0; }
        .totals { margin-top: 16px; } .strong td { font-weight: 600; border-top: 1px solid #e4e7eb; }
        .actions { margin-top: 24px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
        .btn { background: #1d4ed8; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: 15px; cursor: pointer; text-decoration: none; }
        .choices { border: 0; padding: 0; margin: 0 0 12px; display: grid; gap: 6px; } .choices legend { font-weight: 600; margin-bottom: 6px; }
        .btn.secondary { background: #e4e7eb; color: #1f2933; } .footer { color: #52606d; font-size: 14px; margin-top: 24px; }
        {{ $brand->css() }}
        @include('localization.dir-css')
    </style>
</head>
<body>
<div class="card">
    @include('branding.header')
    @if ($testMode)<div class="banner">{{ __('Test mode: this invoice is not real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if ($paymentOutcome ?? null)<div class="error">{{ $paymentOutcome }}</div>@endif
    <p><span class="status {{ $invoice->status->value }}">{{ \App\Billing\Support\Locale::value($invoice->status) }}</span></p>
    @include('hosted._body')
    <div class="actions">
        @if ($canPay)
            <form method="post" action="{{ $payUrl }}">@csrf
                @if (count($choices) > 1)
                    <fieldset class="choices"><legend>{{ __('Choose how you want to pay.') }}</legend>
                        @foreach ($choices as $choice)
                            <label><input type="radio" name="gateway" value="{{ $choice->gatewayId() }}" @checked($loop->first) required> {{ $choice->label() }}</label>
                        @endforeach
                    </fieldset>
                @endif
                <button class="btn" type="submit">{{ __('Pay :amount', ['amount' => \App\Billing\Support\Money::format($invoice->amount_remaining, $invoice->currency)]) }}</button>
            </form>
        @elseif ($invoice->status->value === 'open')
            <span>{{ __('Please pay this invoice using the instructions from :name.', ['name' => $account->name]) }}</span>
        @endif
        <a class="btn secondary" href="{{ $pdfUrl }}">{{ __('Download PDF') }}</a>
    </div>
</div>
</body>
</html>
