<x-mail::message>
# {{ __('Invoice :number from :name', ['number' => $number, 'name' => $business]) }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('Your invoice for **:amount** is ready.', ['amount' => $amount]) }}@if ($dueDate) {{ __('It is due on :date.', ['date' => $dueDate]) }}@endif

<x-mail::button :url="$hostedUrl">
{{ __('View and pay invoice') }}
</x-mail::button>

[{{ __('Download PDF') }}]({{ $pdfUrl }})

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
