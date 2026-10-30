<x-mail::message>
# Credit note {{ $number }}

Hi {{ $name }},

{{ $business }} issued a credit note of **{{ $amount }}**@if ($invoiceNumber) against invoice {{ $invoiceNumber }}@endif.@if ($memo) {{ $memo }}@endif

[Download PDF]({{ $pdfUrl }})

Thanks,<br>
{{ $business }}
</x-mail::message>
