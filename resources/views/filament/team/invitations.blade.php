@php($invitations = app(\App\Filament\Support\TeamManager::class)->pendingInvitations())

<div class="overflow-x-auto">
    @if ($invitations->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No pending invitations.') }}</p>
    @else
        <table class="w-full text-start text-sm" data-test="pending-invitations">
            <thead>
                <tr class="text-gray-500 dark:text-gray-400">
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Email') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Role') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Expires') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Invited by') }}</th>
                    <th class="py-2 text-end font-medium"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invitations as $invitation)
                    <tr wire:key="invitation-{{ $invitation->id }}" class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-2 pe-4">{{ $invitation->email }}</td>
                        <td class="py-2 pe-4">{{ \App\Billing\Support\Locale::value($invitation->role) }}</td>
                        <td class="py-2 pe-4">{{ $invitation->expires_at->diffForHumans() }}</td>
                        <td class="py-2 pe-4">{{ $invitation->inviter?->name ?? '-' }}</td>
                        <td class="flex justify-end gap-2 py-2">
                            {{ ($this->resendInvitationAction)(['invitation' => $invitation->id]) }}
                            {{ ($this->revokeInvitationAction)(['invitation' => $invitation->id]) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
