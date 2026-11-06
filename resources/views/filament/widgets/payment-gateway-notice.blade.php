<x-filament-widgets::widget>
    <x-filament::section :heading="__('No payment gateway connected')" data-notice="no-payment-gateway">
        <p class="text-sm">{{ __('Customers cannot pay online yet. Subscriptions, invoices, renewals and dunning keep working: report each payment with POST /v1/invoices/{id}/pay or "Mark paid" on the invoice.') }}</p>
        <p class="mt-2 text-sm"><a class="text-primary-600 underline" href="{{ $url }}">{{ __('Connect a payment gateway') }}</a></p>
    </x-filament::section>
</x-filament-widgets::widget>
