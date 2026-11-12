<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Billing\Support\Locale::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <title>{{ $table->name }}</title>
    @include('localization.styles')
    <style>
        :root { --bg: #ffffff; --card: #ffffff; --text: #1f2933; --muted: #52606d; --line: #e4e7eb; --accent: #1d4ed8; --accent-text: #ffffff; --soft: #eef2ff; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #111827; --card: #1f2937; --text: #f3f4f6; --muted: #9ca3af; --line: #374151; --accent: #60a5fa; --accent-text: #0b1220; --soft: #1e3a5f; }
        }
        {{ \App\Billing\Support\PricingTableTheme::css(['primary_color' => \App\Billing\Support\Branding::of($account)->primaryColor]) }}
        {{ $css }}
        * { box-sizing: border-box; }
        body { margin: 0; padding: 16px; font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); }
        .banner { background: #fff3cd; color: #1f2933; padding: 8px 12px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; text-align: center; }
        .gone { text-align: center; padding: 32px 0; color: var(--muted); }
        .radio { position: absolute; opacity: 0; pointer-events: none; }
        .toggle { display: flex; justify-content: center; margin-bottom: 20px; }
        .toggle div { display: inline-flex; border: 1px solid var(--line); border-radius: 999px; padding: 3px; }
        .toggle label { padding: 6px 16px; border-radius: 999px; cursor: pointer; font-size: 14px; color: var(--muted); }
        .cards { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); align-items: stretch; }
        .card { display: flex; flex-direction: column; background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 24px; }
        .card.highlight { border: 2px solid var(--accent); background: var(--soft); }
        .badge { align-self: flex-start; font-size: 12px; background: var(--accent); color: var(--accent-text); border-radius: 999px; padding: 2px 10px; margin-bottom: 8px; }
        h2 { margin: 0 0 4px; font-size: 20px; }
        .desc { color: var(--muted); font-size: 14px; margin: 0 0 12px; }
        .amount { font-size: 28px; font-weight: 700; }
        .suffix { color: var(--muted); font-size: 14px; }
        .trial { color: var(--accent); font-size: 13px; font-weight: 600; margin-top: 4px; }
        ul { list-style: none; padding: 0; margin: 16px 0; flex: 1; }
        li { padding: 4px 0; padding-inline-start: 22px; position: relative; font-size: 14px; }
        li::before { content: "\2713"; position: absolute; inset-inline-start: 0; color: var(--accent); }
        .btn { display: block; text-align: center; background: var(--accent); color: var(--accent-text); border-radius: 6px; padding: 10px 16px; text-decoration: none; font-weight: 600; }
        .currencies { display: flex; justify-content: center; gap: 6px; margin-bottom: 16px; }
        .currencies a { padding: 4px 12px; border: 1px solid var(--line); border-radius: 999px; font-size: 13px; color: var(--muted); text-decoration: none; text-transform: uppercase; }
        .currencies a[aria-current] { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .na { color: var(--muted); font-size: 14px; padding: 10px 0; text-align: center; }
        .price { display: none; }
        @foreach (array_keys($intervals) as $i => $key)
        #iv{{ $i }}:checked ~ .cards .price[data-iv="{{ $i }}"] { display: block; }
        #iv{{ $i }}:checked ~ .toggle label[for="iv{{ $i }}"] { background: var(--accent); color: var(--accent-text); }
        #iv{{ $i }}:focus-visible ~ .toggle label[for="iv{{ $i }}"] { outline: 2px solid var(--text); }
        @endforeach
    </style>
</head>
<body>
@unless ($livemode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endunless
@if (! $available)
    <div class="gone">{{ __('This pricing table is no longer available.') }}</div>
@else
<div class="table">
    @php($default = array_search('month:1', array_keys($intervals), true) ?: 0)
    @foreach (array_keys($intervals) as $i => $key)
        <input class="radio" type="radio" name="interval" id="iv{{ $i }}" @checked($i === $default)>
    @endforeach
    @if (count($currencies) > 1)
        <nav class="currencies" aria-label="Currency">
            @foreach ($currencies as $code)<a href="?currency={{ $code }}" @if ($code === $currency) aria-current="true" @endif>{{ $code }}</a>@endforeach
        </nav>
    @endif
    @if (count($intervals) > 1)
        <div class="toggle"><div>
            @foreach ($intervals as $key => $label)<label for="iv{{ $loop->index }}">{{ $label }}</label>@endforeach
        </div></div>
    @endif
    <div class="cards">
        @foreach ($columns as $column)
            <section class="card @if ($column['highlighted']) highlight @endif">
                @if ($column['highlighted'])<span class="badge">{{ __('Most popular') }}</span>@endif
                <h2>{{ $column['name'] }}</h2>
                @if ($column['description'])<p class="desc">{{ $column['description'] }}</p>@endif
                @foreach ($intervals as $key => $label)
                    <div class="price" data-iv="{{ $loop->index }}">
                        @if (isset($column['prices'][$key]))
                            <div><span class="amount">{{ $column['prices'][$key]['amount'] }}</span> <span class="suffix">{{ $column['prices'][$key]['suffix'] }}</span></div>
                            @if ($column['prices'][$key]['trial_period_days'])<div class="trial">{{ __(':days-day free trial', ['days' => \App\Billing\Support\Locale::digits($column['prices'][$key]['trial_period_days'])]) }}</div>@endif
                        @else
                            <div class="na">{{ __('Not offered with :interval billing', ['interval' => strtolower($label)]) }}</div>
                        @endif
                    </div>
                @endforeach
                @if ($column['features'])
                    <ul>@foreach ($column['features'] as $feature)<li>{{ $feature }}</li>@endforeach</ul>
                @else
                    <div style="flex:1"></div>
                @endif
                @foreach ($intervals as $key => $label)
                    <div class="price" data-iv="{{ $loop->index }}">
                        @isset($column['prices'][$key])
                            <a class="btn" href="{{ $column['prices'][$key]['url'] }}" target="_top" rel="noopener">{{ $column['prices'][$key]['button_text'] }}</a>
                        @endisset
                    </div>
                @endforeach
            </section>
        @endforeach
    </div>
</div>
@endif
<script nonce="{{ $nonce }}">
(function () {
    function send() { parent.postMessage({ type: 'pricing-table:resize', height: document.body.scrollHeight + 32 }, '*'); }
    addEventListener('load', send);
    addEventListener('resize', send);
    document.addEventListener('change', send);
    if (window.ResizeObserver) { new ResizeObserver(send).observe(document.body); }
})();
</script>
</body>
</html>
