<x-mail::message>
# {{ __('Your subscription renews soon') }}

{{ __('Hi :name,', ['name' => $name]) }}

{{ __('Your subscription with :business renews on **:date** for **:amount**.', ['business' => $business, 'date' => $renewsAt, 'amount' => $amount]) }}

{{ __('What renews:') }}

@foreach ($items as $item)
- {{ $item['quantity'] ? __(':name × :quantity', ['name' => $item['name'], 'quantity' => $item['quantity']]) : $item['name'] }}
@endforeach

{{ __('To change or cancel it before it renews, manage your subscription in the customer portal.') }}

<x-mail::button :url="$portalUrl">
{{ __('Manage subscription') }}
</x-mail::button>

{{ __('Thanks,') }}<br>
{{ $business }}
</x-mail::message>
