@php use App\Billing\Support\Money; @endphp
<div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
    <p class="mb-2 text-sm font-medium">{{ __('Preview') }}</p>
    @if ($preview && ! isset($preview['error']) && $preview['prorations'] !== 0)
        <p class="mb-2 text-sm text-gray-500">{{ __('Proration adjustment: :amount', ['amount' => Money::format($preview['prorations'], $preview['currency'])]) }}</p>
    @endif
    @include('filament.subscriptions.invoice-summary', ['preview' => $preview])
</div>
