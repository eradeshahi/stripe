@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
@php
    $brand = $mailBranding ?? null;
    $fill = $color === 'primary' ? ($brand['primary_color'] ?? null) : null;
@endphp
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<a href="{{ $url }}" class="button button-{{ $color }}" target="_blank" rel="noopener" @if ($fill) style="background-color: {{ $fill }}; border-top: 8px solid {{ $fill }}; border-bottom: 8px solid {{ $fill }}; border-left: 18px solid {{ $fill }}; border-right: 18px solid {{ $fill }}; color: {{ $brand['primary_text'] }};" @endif>{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
