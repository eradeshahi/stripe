<x-mail::message>
# {{ __('Your subscription was canceled') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ $canceledAt ? __('Your subscription with :business was canceled on :date.', ['business' => $business, 'date' => $canceledAt]) : __('Your subscription with :business was canceled.', ['business' => $business]) }}

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
