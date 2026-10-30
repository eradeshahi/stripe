<x-mail::message>
# Invoice {{ $number }} from {{ $business }}

Hi {{ $name }},

Here is your invoice for **{{ $amount }}**.@if ($dueDate) It is due on {{ $dueDate }}.@endif

<x-mail::button :url="$hostedUrl">
View and pay invoice
</x-mail::button>

[Download PDF]({{ $pdfUrl }})

Thanks,<br>
{{ $business }}
</x-mail::message>
