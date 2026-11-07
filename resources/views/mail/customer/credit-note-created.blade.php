<x-mail::message>
# {{ __('Credit note :number', ['number' => $number]) }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ $invoiceNumber ? __(':business issued a credit note of **:amount** against invoice :invoice.', ['business' => $business, 'amount' => $amount, 'invoice' => $invoiceNumber]) : __(':business issued a credit note of **:amount**.', ['business' => $business, 'amount' => $amount]) }}@if ($memo) {{ $memo }}@endif

[{{ __('View credit note') }}]({{ $hostedUrl }}) | [{{ __('Download PDF') }}]({{ $pdfUrl }})

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
