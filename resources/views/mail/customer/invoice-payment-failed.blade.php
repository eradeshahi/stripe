<x-mail::message>
# {{ __('Your payment did not go through') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('We could not collect **:amount** for invoice :number from :business.', ['amount' => $amount, 'number' => $number, 'business' => $business]) }}@if ($reason) {{ __('Reason: :reason', ['reason' => $reason]) }}@endif

{{ __('Please pay it as soon as possible to keep your subscription active.') }}

<x-mail::button :url="$hostedUrl">
{{ __('Pay invoice') }}
</x-mail::button>

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
