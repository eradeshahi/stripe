<x-mail::message>
# Invoice {{ $number }} from {{ $business }}

Hi {{ $name }},

Your invoice for **{{ $amount }}** is ready.@if ($dueDate) It is due on {{ $dueDate }}.@endif

<x-mail::button :url="$hostedUrl">
View and pay invoice
</x-mail::button>

[Download PDF]({{ $pdfUrl }})

Thanks,<br>
{{ $business }}
</x-mail::message>
