<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Redirecting to the payment page') }}</title>
    <style>body { font-family: system-ui, sans-serif; text-align: center; padding: 64px 16px; color: #1f2933; } button { background: #1d4ed8; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: 15px; cursor: pointer; }</style>
</head>
<body>
<form id="gateway" method="post" action="{{ $redirect->url }}">
    @foreach ($redirect->fields as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <p>{{ __('Redirecting to the payment page') }}</p>
    <button type="submit">{{ __('Continue to payment') }}</button>
</form>
<script nonce="{{ $nonce }}">document.getElementById('gateway').submit();</script>
</body>
</html>
