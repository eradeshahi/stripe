@php($brand = \App\Billing\Support\Branding::of($account ?? null))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title')</title>
    @yield('head')
    @include('localization.styles')
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2933; margin: 0; padding: 24px 16px; }
        .card { max-width: 640px; margin: 0 auto 16px; background: #fff; border-radius: 8px; padding: 28px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .banner { background: #fff3cd; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .error { background: #fde2e1; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        .ok { background: #d1f2d9; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
        table { border-collapse: collapse; width: 100%; } th, td { text-align: start; padding: 8px 4px; border-bottom: 1px solid #e4e7eb; }
        td.num, th.num { text-align: end; }
        label { display: block; font-size: 14px; margin: 12px 0 4px; } input, select, textarea { width: 100%; box-sizing: border-box; padding: 8px; border: 1px solid #cbd2d9; border-radius: 6px; font-size: 15px; }
        .qty { width: 80px; }
        .shipping { border: 0; padding: 0; margin: 16px 0 0; } .shipping legend { font-weight: 600; }
        .consent { display: flex; gap: 8px; align-items: flex-start; margin-top: 16px; } .consent input { width: auto; margin-top: 2px; }
        .btn { background: #1d4ed8; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: 15px; cursor: pointer; text-decoration: none; display: inline-block; }
        .choices { border: 0; padding: 0; margin: 12px 0; display: grid; gap: 6px; } .choices legend { font-weight: 600; margin-bottom: 6px; }
        .btn.secondary { background: #e4e7eb; color: #1f2933; } .btn.danger { background: #b42318; }
        .muted { color: #52606d; font-size: 14px; } .row { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; margin-top: 16px; }
        .status { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 13px; background: #e4e7eb; }
        .brand { max-width: 640px; margin: 0 auto; }
        {{ $brand->css() }}
    </style>
</head>
<body>
<div class="brand">@include('branding.header')</div>
@yield('content')
</body>
</html>
