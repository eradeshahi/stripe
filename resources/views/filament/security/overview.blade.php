@php
    $labels = [
        'login_succeeded' => __('Signed in'), 'login_failed' => __('Failed sign-in'), 'mfa_failed' => __('Wrong two-factor code'),
        'lockout' => __('Sign-in temporarily blocked'), 'account_locked' => __('Account locked'), 'account_unlocked' => __('Account unlocked'),
        'new_device' => __('Sign-in from a new device'), 'password_changed' => __('Password changed'),
        'password_reset_requested' => __('Password reset requested'), 'password_reset_completed' => __('Password reset'),
        'mfa_enabled' => __('Two-factor enabled'), 'mfa_disabled' => __('Two-factor disabled'), 'recovery_code_used' => __('Recovery code used'),
        'recovery_codes_regenerated' => __('Recovery codes regenerated'), 'sessions_revoked' => __('Other sessions signed out'),
        'password_confirmation_failed' => __('Wrong password on a sensitive action'), 'invitation_accepted' => __('Invitation accepted'),
    ];
@endphp
<div class="grid gap-6">
    <x-filament::section heading="{{ __('Two-factor authentication') }}">
        <p class="text-sm">
            @if ($user->hasMultiFactor())
                <x-filament::badge color="success" class="inline-flex">{{ __('On') }}</x-filament::badge>
                {{ __(':count recovery codes left.', ['count' => \App\Billing\Support\Locale::digits(count($user->app_authentication_recovery_codes ?? []))]) }}
            @else
                <x-filament::badge color="gray" class="inline-flex">{{ __('Off') }}</x-filament::badge>
                @if ($user->requiresMultiFactor()) {{ __('Required for your role.') }} @endif
            @endif
            <x-filament::link :href="$profileUrl">{{ __('Manage on your profile') }}</x-filament::link>
        </p>
    </x-filament::section>

    <x-filament::section heading="{{ __('Active sessions') }}">
        @if ($sessions->isEmpty())
            <p class="text-sm text-gray-500">{{ __('Session listing needs the database session driver (SESSION_DRIVER=database).') }}</p>
        @else
            <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                @foreach ($sessions as $session)
                    <li class="py-2">
                        <span class="font-medium">{{ $session->ip_address ?? __('unknown IP') }}</span>
                        @if ($session->current) <x-filament::badge color="primary" class="inline-flex">{{ __('This session') }}</x-filament::badge> @endif
                        <div class="text-gray-500">{{ \Illuminate\Support\Str::limit($session->user_agent, 120) }} - {{ __('active :time', ['time' => \Illuminate\Support\Carbon::createFromTimestamp($session->last_activity)->diffForHumans()]) }}</div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section heading="{{ __('Recent activity') }}">
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @forelse ($events as $event)
                <li class="py-2">
                    <span class="font-medium">{{ $labels[$event->type] ?? $event->type }}</span>
                    <span class="text-gray-500">- {{ __(':time from :ip', ['time' => $event->created_at?->diffForHumans(), 'ip' => $event->ip ?? __('unknown IP')]) }}</span>
                </li>
            @empty
                <li class="py-2 text-gray-500">{{ __('No activity yet.') }}</li>
            @endforelse
        </ul>
    </x-filament::section>

    <x-filament::section heading="{{ __('Known devices') }}">
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @forelse ($devices as $device)
                <li class="py-2">
                    <span class="font-medium">{{ \Illuminate\Support\Str::limit($device->user_agent, 100) ?: __('Unknown browser') }}</span>
                    <span class="text-gray-500">- {{ __(':network, last seen :time', ['network' => \App\Security\DeviceTracker::network($device->ip), 'time' => $device->last_seen_at?->diffForHumans()]) }}</span>
                </li>
            @empty
                <li class="py-2 text-gray-500">{{ __('No devices yet.') }}</li>
            @endforelse
        </ul>
    </x-filament::section>
</div>
