<x-mail::message>
# {{ __('Payment due for invoice :number', ['number' => $number]) }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('We are waiting for your payment of **:amount** to :business.', ['amount' => $amount, 'business' => $business]) }}

<x-mail::button :url="$hostedUrl">
{{ __('Pay invoice') }}
</x-mail::button>

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
