<x-mail::message>
# Payment due for invoice {{ $number }}

Hi {{ $name }},

We are waiting for your payment of **{{ $amount }}** to {{ $business }}.

<x-mail::button :url="$hostedUrl">
Pay invoice
</x-mail::button>

Thanks,<br>
{{ $business }}
</x-mail::message>
