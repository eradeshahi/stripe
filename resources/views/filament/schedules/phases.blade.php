<ol class="space-y-3">
    @foreach ($phases as $phase)
        <li class="rounded-lg border p-3 text-sm {{ $phase['current'] ? 'border-primary-500' : 'border-gray-200 dark:border-white/10' }}">
            <p class="font-medium">
                Phase {{ $phase['position'] + 1 }}
                @if ($phase['current'])
                    <span class="ms-1 rounded bg-primary-100 px-1.5 text-xs text-primary-700">current</span>
                @endif
            </p>
            <p class="text-xs text-gray-500">
                {{ $phase['start']->format('j M Y H:i') }} to {{ $phase['end']->format('j M Y H:i') }}
                @if ($phase['iterations']) &middot; {{ $phase['iterations'] }} iteration(s) @endif
                @if ($phase['trial_end']) &middot; trial until {{ $phase['trial_end']->format('j M Y') }} @endif
            </p>
            <ul class="mt-1 list-disc ps-5">
                @foreach ($phase['items'] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </li>
    @endforeach
</ol>
