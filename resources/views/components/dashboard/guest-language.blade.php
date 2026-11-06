<form method="POST" action="{{ route('filament.dashboard.guest-language') }}" class="mt-4 flex items-center justify-center gap-3 text-sm">
    @csrf
    @foreach (['en' => 'English', 'fa' => 'فارسی'] as $code => $name)
        <button type="submit" name="locale" value="{{ $code }}" lang="{{ $code }}"
            @class(['underline-offset-2 hover:underline', 'font-semibold' => app()->getLocale() === $code, 'text-gray-500 dark:text-gray-400' => app()->getLocale() !== $code])
            @if (app()->getLocale() === $code) aria-current="true" @endif>{{ $name }}</button>
    @endforeach
</form>
