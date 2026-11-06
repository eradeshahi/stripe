<div class="space-y-1 text-sm">
    @forelse ($deliveries as $delivery)
        <div class="flex flex-wrap items-center gap-x-4">
            <span class="break-all">{{ $delivery->endpoint?->url ?? __('(deleted endpoint)') }}</span>
            <span class="{{ match ($delivery->status) { 'succeeded' => 'text-green-600', 'failed' => 'text-red-600', default => 'text-amber-600' } }}">{{ \App\Billing\Support\Locale::value($delivery->status) }}</span>
            <span class="text-gray-500">{{ __(':count attempt(s)', ['count' => $delivery->attempts]) }}{{ $delivery->trigger === 'manual' ? ', '.__('resent') : '' }}</span>
        </div>
    @empty
        <p class="text-gray-500">{{ __('Not sent to any endpoint.') }}</p>
    @endforelse
</div>
