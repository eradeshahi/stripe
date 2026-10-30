<div class="space-y-1 text-sm">
    @forelse ($deliveries as $delivery)
        <div class="flex flex-wrap items-center gap-x-4">
            <span class="break-all">{{ $delivery->endpoint?->url ?? '(deleted endpoint)' }}</span>
            <span class="{{ match ($delivery->status) { 'succeeded' => 'text-green-600', 'failed' => 'text-red-600', default => 'text-amber-600' } }}">{{ $delivery->status }}</span>
            <span class="text-gray-500">{{ $delivery->attempts }} attempt(s){{ $delivery->trigger === 'manual' ? ', resent' : '' }}</span>
        </div>
    @empty
        <p class="text-gray-500">Not sent to any endpoint.</p>
    @endforelse
</div>
