<x-mail::message>
# Receipt for invoice {{ $number }}

Hi {{ $name }},

We received your payment of **{{ $amount }}** on {{ $paidAt }}. Thank you!

<x-mail::button :url="$hostedUrl">
View invoice
</x-mail::button>

[Download PDF]({{ $pdfUrl }})

Thanks,<br>
{{ $business }}
</x-mail::message>
