@php use App\Billing\Support\Money; @endphp
@if (! $preview)
    <p class="text-sm text-gray-500">{{ __('Pick a price to see the preview.') }}</p>
@elseif (isset($preview['error']))
    <p class="text-sm text-gray-500">{{ $preview['error'] }}</p>
@else
    @php $cur = $preview['currency']; @endphp
    <div class="space-y-2 text-sm">
        @if ($preview['period_end'])
            <p class="text-gray-500">{{ __('Next period ends :date', ['date' => \App\Billing\Support\LocalDate::format($preview['period_end'], 'j M Y H:i')]) }}</p>
        @endif
        <table class="w-full">
            @forelse ($preview['lines'] as $line)
                <tr class="border-b border-gray-100 dark:border-white/10">
                    <td class="py-1 pe-3">
                        {{ $line['description'] }}
                        @if ($line['proration'])
                            <span class="ms-1 rounded bg-warning-100 px-1.5 text-xs text-warning-700">{{ __('proration') }}</span>
                        @endif
                    </td>
                    <td class="py-1 text-end font-mono">{{ Money::format($line['amount'], $cur) }}</td>
                </tr>
            @empty
                <tr><td class="py-1 text-gray-500">{{ __('No charges.') }}</td></tr>
            @endforelse
            @if ($preview['discount'])
                <tr><td class="py-1 pe-3">{{ __('Discount') }}</td><td class="py-1 text-end font-mono">-{{ Money::format($preview['discount'], $cur) }}</td></tr>
            @endif
            @if ($preview['credits'] ?? 0)
                <tr><td class="py-1 pe-3">{{ __('Credits applied') }}</td><td class="py-1 text-end font-mono">-{{ Money::format($preview['credits'], $cur) }}</td></tr>
            @endif
            @if ($preview['tax'])
                <tr><td class="py-1 pe-3">{{ __('Tax') }}</td><td class="py-1 text-end font-mono">{{ Money::format($preview['tax'], $cur) }}</td></tr>
            @endif
            <tr class="font-semibold"><td class="pt-2 pe-3">{{ __('Total') }}</td><td class="pt-2 text-end font-mono">{{ Money::format($preview['total'], $cur) }}</td></tr>
            <tr><td class="pe-3 text-gray-500">{{ __('Amount due after customer balance') }}</td><td class="text-end font-mono">{{ Money::format($preview['amount_due'], $cur) }}</td></tr>
        </table>
    </div>
@endif
