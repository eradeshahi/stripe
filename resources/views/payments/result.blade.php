@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $account->name }}</title>
    @include('localization.styles')
    <style>body { font-family: system-ui, sans-serif; text-align: center; padding: 64px 16px; color: #1f2933; }</style>
</head>
<body>
@include('branding.header', ['align' => 'center'])
@if ($payment->status->value === 'succeeded')
    <h1>{{ __('Payment received') }}</h1>
    <p>{{ __('Thank you. :name has received your payment of :amount.', ['name' => $account->name, 'amount' => \App\Billing\Support\Money::format($payment->amount, $payment->currency)]) }}</p>
@elseif (in_array($payment->status->value, ['failed', 'canceled'], true))
    <h1>{{ __('The payment was not completed') }}</h1>
    <p>{{ __('No money was taken. You can try again from the invoice :name sent you.', ['name' => $account->name]) }}</p>
@else
    <h1>{{ __('Waiting for the payment to be confirmed') }}</h1>
    <p>{{ __(':name will confirm the payment as soon as the payment gateway does.', ['name' => $account->name]) }}</p>
@endif
</body>
</html>
