<x-mail::message>
# {{ __('Receipt for invoice :number', ['number' => $number]) }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('We received your payment of **:amount** on :date. Thank you!', ['amount' => $amount, 'date' => $paidAt]) }}

<x-mail::button :url="$hostedUrl">
{{ __('View invoice') }}
</x-mail::button>

[{{ __('Download PDF') }}]({{ $pdfUrl }})

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
