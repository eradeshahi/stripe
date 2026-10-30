<div x-data="{ copied: false }" class="space-y-3">
    <div class="flex items-center gap-2">
        <code class="flex-1 break-all rounded-lg bg-gray-100 px-3 py-2 text-sm dark:bg-gray-800" x-ref="secret">{{ $secret }}</code>
        <button type="button" class="rounded-lg border px-3 py-2 text-sm"
            x-on:click="navigator.clipboard.writeText($refs.secret.innerText); copied = true"
            x-text="copied ? 'Copied' : 'Copy'"></button>
    </div>
    <p class="text-sm text-gray-500">Use it to verify the <code>Billing-Signature</code> header on every delivery. Keep it private.</p>
</div>
