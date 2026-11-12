<x-mail::message>
# {{ __('Your card is expiring soon') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('Your :brand card ending in :last4 expires at the end of :expiry. Your subscription with :business is charged to this card.', ['brand' => $brand, 'last4' => $last4, 'expiry' => $expiry, 'business' => $business]) }}

{{ __('Please update your payment method so your subscription continues without interruption.') }}

<x-mail::button :url="$portalUrl">
{{ __('Update payment method') }}
</x-mail::button>

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
