<x-mail::message>
# {{ __('Refund receipt') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __(':business refunded **:amount** to you on :date.', ['business' => $business, 'amount' => $amount, 'date' => $refundedAt]) }}

@if ($number)
{{ $paid ? __('It refunds your payment of :paid for invoice :number.', ['paid' => $paid, 'number' => $number]) : __('It refunds your payment for invoice :number.', ['number' => $number]) }}
@endif

{{ __('Refunds can take a few days to appear on your statement.') }}

@if ($hostedUrl)
<x-mail::button :url="$hostedUrl">
{{ __('View invoice') }}
</x-mail::button>
@endif

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
