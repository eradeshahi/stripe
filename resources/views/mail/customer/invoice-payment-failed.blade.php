<x-mail::message>
# Your payment did not go through

Hi {{ $name }},

We could not collect **{{ $amount }}** for invoice {{ $number }} from {{ $business }}.@if ($reason) Reason: {{ $reason }}@endif

Please pay it as soon as possible to keep your subscription active.

<x-mail::button :url="$hostedUrl">
Pay invoice
</x-mail::button>

Thanks,<br>
{{ $business }}
</x-mail::message>
