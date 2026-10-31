@if ($events->isEmpty())
    <p class="text-sm text-gray-500">{{ __('No events yet.') }}</p>
@else
    <ol class="space-y-3 border-s border-gray-200 ps-4 dark:border-white/10">
        @foreach ($events as $event)
            <li class="relative text-sm">
                <span class="absolute -start-[21px] top-1.5 size-2 rounded-full bg-primary-500"></span>
                <p class="font-mono text-xs">{{ $event->type }}</p>
                <p class="text-xs text-gray-500">
                    {{ \App\Billing\Support\LocalDate::format($event->created_at, 'j M Y H:i:s') }} &middot; {{ $event->object_id }}
                    @if ($event->previous_attributes)
                        &middot; {{ __('changed') }}: {{ implode(', ', array_slice(array_keys($event->previous_attributes), 0, 6)) }}
                    @endif
                </p>
            </li>
        @endforeach
    </ol>
@endif
