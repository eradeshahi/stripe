@php($brand = $mailBranding ?? null)
<x-mail::layout>
{{-- Header: the account's logo, or its icon and name, for branded customer emails --}}
<x-slot:header>
@if ($brand)
<tr>
<td class="header" @if ($brand['secondary_color']) style="border-top: 4px solid {{ $brand['secondary_color'] }};" @endif>
@if ($brand['image'])
<img src="{{ $brand['image'] }}" alt="{{ $brand['name'] }}" style="{{ $brand['logo'] ? 'max-height: 48px; max-width: 240px;' : 'height: 40px; width: 40px; border-radius: 8px; vertical-align: middle;' }}">
@endif
@if (! $brand['image'] || ! $brand['logo'])
<span style="vertical-align: middle; color: #18181b; font-size: 19px; font-weight: bold;">{{ $brand['name'] }}</span>
@endif
</td>
</tr>
@else
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
@endif
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $brand['name'] ?? config('app.name') }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
