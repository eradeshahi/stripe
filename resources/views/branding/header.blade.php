{{-- The account's logo (else icon) above a customer page; $embed inlines it for dompdf, which must not fetch URLs. --}}
@if ($brandImage = $brand->image($embed ?? false))
    <div class="brand-mark" style="margin: 0 0 16px; text-align: {{ $align ?? (\App\Billing\Support\Locale::isPersian() ? 'right' : 'left') }}"><img src="{{ $brandImage['src'] }}" width="{{ $brandImage['width'] }}" height="{{ $brandImage['height'] }}" alt="{{ $brand->name }}" style="border-radius: {{ $brandImage['logo'] ? '0' : '8px' }}"></div>
@endif
