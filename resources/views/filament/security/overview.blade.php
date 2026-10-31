@php
    $labels = [
        'login_succeeded' => 'Signed in', 'login_failed' => 'Failed sign-in', 'mfa_failed' => 'Wrong two-factor code',
        'lockout' => 'Sign-in temporarily blocked', 'account_locked' => 'Account locked', 'account_unlocked' => 'Account unlocked',
        'new_device' => 'Sign-in from a new device', 'password_changed' => 'Password changed',
        'password_reset_requested' => 'Password reset requested', 'password_reset_completed' => 'Password reset',
        'mfa_enabled' => 'Two-factor enabled', 'mfa_disabled' => 'Two-factor disabled', 'recovery_code_used' => 'Recovery code used',
        'recovery_codes_regenerated' => 'Recovery codes regenerated', 'sessions_revoked' => 'Other sessions signed out',
        'password_confirmation_failed' => 'Wrong password on a sensitive action', 'invitation_accepted' => 'Invitation accepted',
    ];
@endphp
<div class="grid gap-6">
    <x-filament::section heading="Two-factor authentication">
        <p class="text-sm">
            @if ($user->hasMultiFactor())
                <x-filament::badge color="success" class="inline-flex">On</x-filament::badge>
                {{ count($user->app_authentication_recovery_codes ?? []) }} recovery codes left.
            @else
                <x-filament::badge color="gray" class="inline-flex">Off</x-filament::badge>
                @if ($user->requiresMultiFactor()) Required for your role. @endif
            @endif
            <x-filament::link :href="$profileUrl">Manage on your profile</x-filament::link>
        </p>
    </x-filament::section>

    <x-filament::section heading="Active sessions">
        @if ($sessions->isEmpty())
            <p class="text-sm text-gray-500">Session listing needs the database session driver (SESSION_DRIVER=database).</p>
        @else
            <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                @foreach ($sessions as $session)
                    <li class="py-2">
                        <span class="font-medium">{{ $session->ip_address ?? 'unknown IP' }}</span>
                        @if ($session->current) <x-filament::badge color="primary" class="inline-flex">This session</x-filament::badge> @endif
                        <div class="text-gray-500">{{ \Illuminate\Support\Str::limit($session->user_agent, 120) }} - active {{ \Illuminate\Support\Carbon::createFromTimestamp($session->last_activity)->diffForHumans() }}</div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section heading="Recent activity">
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @forelse ($events as $event)
                <li class="py-2">
                    <span class="font-medium">{{ $labels[$event->type] ?? $event->type }}</span>
                    <span class="text-gray-500">- {{ $event->created_at?->diffForHumans() }} from {{ $event->ip ?? 'unknown IP' }}</span>
                </li>
            @empty
                <li class="py-2 text-gray-500">No activity yet.</li>
            @endforelse
        </ul>
    </x-filament::section>

    <x-filament::section heading="Known devices">
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @forelse ($devices as $device)
                <li class="py-2">
                    <span class="font-medium">{{ \Illuminate\Support\Str::limit($device->user_agent, 100) ?: 'Unknown browser' }}</span>
                    <span class="text-gray-500">- {{ \App\Security\DeviceTracker::network($device->ip) }}, last seen {{ $device->last_seen_at?->diffForHumans() }}</span>
                </li>
            @empty
                <li class="py-2 text-gray-500">No devices yet.</li>
            @endforelse
        </ul>
    </x-filament::section>
</div>
