<div class="space-y-4 text-sm">
    @forelse ($attempts as $attempt)
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <strong>{{ __('Attempt :number', ['number' => $attempt->attempt_number]) }}</strong>
                <span>{{ \App\Billing\Support\LocalDate::format($attempt->created_at, 'Y-m-d H:i:s') }}</span>
                <span class="{{ $attempt->http_status && $attempt->http_status < 300 ? 'text-green-600' : 'text-red-600' }}">
                    {{ $attempt->http_status ? 'HTTP '.$attempt->http_status : ($attempt->error ?? __('No response')) }}
                </span>
                <span>{{ $attempt->duration_ms }} ms</span>
            </div>
            <dl class="mt-2 grid grid-cols-[auto,1fr] gap-x-3 gap-y-1 text-xs text-gray-500">
                <dt>POST</dt><dd class="break-all">{{ $attempt->request_url }}</dd>
                <dt>{{ __('Resolved IP') }}</dt><dd>{{ $attempt->resolved_ip ?? '-' }}</dd>
                <dt>Signature t</dt><dd>{{ $attempt->signature_t ?? '-' }}</dd>
            </dl>
            <p class="mt-2 text-xs font-medium">{{ __('Response') }}</p>
            <pre class="max-h-40 overflow-auto rounded bg-gray-100 p-2 text-xs dark:bg-gray-800">{{ $attempt->response_body ?? __('(empty)') }}</pre>
        </div>
    @empty
        <p class="text-gray-500">{{ __('No attempts yet.') }}</p>
    @endforelse

    <div>
        <p class="mb-1 text-xs font-medium">{{ __('Request body (identical on every attempt)') }}</p>
        <pre class="max-h-72 overflow-auto rounded-lg bg-gray-100 p-3 text-xs dark:bg-gray-800">{{ $payload }}</pre>
    </div>
</div>
