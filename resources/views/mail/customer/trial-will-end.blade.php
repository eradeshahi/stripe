<x-mail::message>
# {{ __('Your trial ends soon') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('Your free trial with :business ends on **:date**. After that your subscription continues as a paid one.', ['business' => $business, 'date' => $trialEnd]) }}

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
