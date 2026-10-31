<ol class="space-y-3">
    @foreach ($phases as $phase)
        <li class="rounded-lg border p-3 text-sm {{ $phase['current'] ? 'border-primary-500' : 'border-gray-200 dark:border-white/10' }}">
            <p class="font-medium">
                {{ __('Phase :number', ['number' => \App\Billing\Support\Locale::digits($phase['position'] + 1)]) }}
                @if ($phase['current'])
                    <span class="ms-1 rounded bg-primary-100 px-1.5 text-xs text-primary-700">{{ __('current') }}</span>
                @endif
            </p>
            <p class="text-xs text-gray-500">
                {{ __(':start to :end', ['start' => \App\Billing\Support\LocalDate::format($phase['start'], 'j M Y H:i'), 'end' => \App\Billing\Support\LocalDate::format($phase['end'], 'j M Y H:i')]) }}
                @if ($phase['iterations']) &middot; {{ __(':count iteration(s)', ['count' => \App\Billing\Support\Locale::digits($phase['iterations'])]) }} @endif
                @if ($phase['trial_end']) &middot; {{ __('trial until :date', ['date' => \App\Billing\Support\LocalDate::format($phase['trial_end'], 'j M Y')]) }} @endif
            </p>
            <ul class="mt-1 list-disc ps-5">
                @foreach ($phase['items'] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </li>
    @endforeach
</ol>
