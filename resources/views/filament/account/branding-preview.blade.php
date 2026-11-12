@php
    $image = $brand->image();
    $button = $primary ?? '#1d4ed8';
    $text = \App\Billing\Support\PricingTableTheme::light($button) ? '#111827' : '#ffffff';
@endphp
<div>
    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Preview') }}</p>
    <div class="mt-2 rounded-lg p-6" style="background: #f4f5f7; color: #1f2933">
        <div style="max-width: 420px; margin: 0 auto; background: #fff; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.08); @if ($secondary) border-top: 4px solid {{ $secondary }}; @endif">
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px">
                @if ($image)<img src="{{ $image['src'] }}" width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="" style="border-radius: {{ $image['logo'] ? '0' : '6px' }}">@endif
                @unless ($image['logo'] ?? false)<strong>{{ $brand->name }}</strong>@endunless
            </div>
            <p style="font-size: 14px; color: #52606d; margin: 0 0 16px">{{ __('Invoice :number', ['number' => 'ACME-0001']) }}</p>
            <span style="display: inline-block; background: {{ $button }}; color: {{ $text }}; border-radius: 6px; padding: 8px 16px; font-size: 14px">{{ __('Pay :amount', ['amount' => '$20.00']) }}</span>
        </div>
    </div>
    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('New images show here after you save.') }}</p>
</div>
