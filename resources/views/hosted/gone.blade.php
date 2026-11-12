@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Link expired') }}</title>
    @include('localization.styles')
    <style>body { font-family: system-ui, sans-serif; text-align: center; padding: 64px 16px; color: #1f2933; }</style>
</head>
<body>
@include('branding.header', ['align' => 'center'])
<h1>{{ __('This link has expired') }}</h1>
<p>{{ __('Please contact :name for a new invoice link.', ['name' => $account->name]) }}</p>
</body>
</html>
