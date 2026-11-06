@php($report = $this->getReport())
<x-filament-panels::page>
    <div class="space-y-4">
        <p class="text-sm text-gray-500">
            {{ __('Platform-wide counts only. Checked :time.', ['time' => \Carbon\Carbon::createFromTimestamp($report['checked_at'])->diffForHumans()]) }}
        </p>

        <div @class(['rounded-lg px-4 py-3 text-sm font-semibold', 'bg-emerald-50 text-emerald-700' => $report['status'] === 'ok', 'bg-red-50 text-red-700' => $report['status'] !== 'ok'])>
            {{ $report['status'] === 'ok' ? __('All systems healthy') : __('Unhealthy') }}
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($report['checks'] as $name => $check)
                <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold capitalize">{{ __(str_replace('_', ' ', $name)) }}</h3>
                        <span @class(['text-xs font-semibold', 'text-emerald-600' => $check['ok'], 'text-red-600' => ! $check['ok']])>{{ $check['ok'] ? __('OK') : __('FAIL') }}</span>
                    </div>
                    <dl class="mt-2 space-y-1 text-sm">
                        @foreach (collect($check)->except('ok') as $key => $value)
                            <div class="flex justify-between gap-4">
                                <dt class="text-gray-500">{{ __(str_replace('_', ' ', $key)) }}</dt>
                                <dd class="font-mono">{{ is_array($value) ? json_encode($value) : (is_bool($value) ? ($value ? __('yes') : __('no')) : ($value ?? '-')) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
        </div>
    </div>
</x-filament-panels::page>
