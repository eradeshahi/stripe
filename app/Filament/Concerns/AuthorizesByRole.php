<?php

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Add to a Filament Resource: everyone in the account can read, only roles holding the write ability can mutate.
 * Override writeAbility() with 'developers.write' or 'settings.write' for non-billing resources.
 * Custom row/header actions are not covered; guard them with ->visible(fn () => Gate::allows(...)).
 */
trait AuthorizesByRole
{
    protected static function writeAbility(): string
    {
        return 'billing.write';
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $name = $action instanceof UnitEnum ? $action->name : $action;

        if (in_array($name, ['viewAny', 'view'], true) || Gate::allows(static::writeAbility())) {
            return Response::allow();
        }

        return Response::deny();
    }
}
