<div class="fi-section mt-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Dashboard language') }}</h3>
    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Overrides the account language for you only.') }}</p>
    <form wire:submit="save" class="mt-4 flex flex-wrap items-center gap-3">
        <select wire:model="locale" id="language-preference" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-800 dark:text-white">
            @foreach ($options as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
        <button type="submit" class="rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white hover:bg-primary-500">{{ __('Save') }}</button>
    </form>
</div>
