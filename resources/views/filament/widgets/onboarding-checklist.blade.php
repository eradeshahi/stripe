<x-filament-widgets::widget>
    <x-filament::section heading="{{ __('Get started') }}" :description="__(':done of :total steps done', ['done' => \App\Billing\Support\Locale::digits($done), 'total' => \App\Billing\Support\Locale::digits(count($steps))])">
        <ul class="space-y-3">
            @foreach ($steps as $step)
                <li class="flex items-start gap-3" data-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}">
                    <span @class(['mt-0.5 inline-flex h-5 w-5 items-center justify-center rounded-full text-xs font-bold', 'bg-emerald-600 text-white' => $step['done'], 'border border-gray-300 text-transparent' => ! $step['done']])>&#10003;</span>
                    <div class="flex-1">
                        <p @class(['text-sm font-medium', 'line-through text-gray-400' => $step['done']])>{{ __($step['label']) }}</p>
                        <p class="text-xs text-gray-500">{{ __($step['hint']) }}</p>
                    </div>
                    @if ($step['key'] === 'live_access' && ! $step['done'] && $canRequest)
                        <x-filament::button size="xs" wire:click="requestLiveAccess">{{ __('Request access') }}</x-filament::button>
                    @elseif ($step['key'] === 'live_access' && $step['done'] && ! $liveEnabled)
                        <span class="text-xs text-amber-600">{{ __('Awaiting approval') }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-widgets::widget>
