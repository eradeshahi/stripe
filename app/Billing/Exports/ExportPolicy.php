<?php

namespace App\Billing\Exports;

use App\Models\User;

/**
 * Filament's download route has no billing context: only the user who asked for an export may download it, and
 * only while still a member of the account it was made in.
 */
class ExportPolicy
{
    public function view(User $user, TenantExport $export): bool
    {
        return (string) $export->user_id === (string) $user->getKey()
            && $export->account_id !== null
            && $user->roleIn($export->account_id) !== null;
    }
}
