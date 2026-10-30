<x-mail::message>
# Your subscription was canceled

Hi {{ $name }},

Your subscription with {{ $business }} was canceled{{ $canceledAt ? ' on '.$canceledAt : '' }}.

Thanks,<br>
{{ $business }}
</x-mail::message>
