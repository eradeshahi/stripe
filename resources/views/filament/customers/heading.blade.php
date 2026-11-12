<span style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;">
    <span>{{ $title }}</span>
    @unless ($customer->livemode)
        <x-filament::badge color="warning">{{ __('Test mode') }}</x-filament::badge>
    @endunless
    @if ($customer->delinquent)
        <x-filament::badge color="danger">{{ __('Delinquent') }}</x-filament::badge>
    @endif
</span>
