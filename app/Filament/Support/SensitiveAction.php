<?php

namespace App\Filament\Support;

use App\Security\PasswordConfirmation;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;

/**
 * Reusable password re-confirmation for dashboard actions: adds a "Your password" field to the action's form while
 * the last confirmation is older than security.password_confirmation_seconds. The services behind these actions
 * also call PasswordConfirmation::ensureRecent(), so skipping the UI does not skip the check.
 */
final class SensitiveAction
{
    /** @param  array<Component>|Closure|null  $schema  the action's own form fields */
    public static function protect(Action $action, array|Closure|null $schema = null): Action
    {
        return $action
            ->schema(fn (Action $action) => [
                ...array_values(array_filter((array) ($schema instanceof Closure ? $action->evaluate($schema) : $schema))),
                self::field(),
            ])
            ->before(function (Action $action): void {
                if (! app(PasswordConfirmation::class)->isRecent()) {
                    Notification::make()->warning()->title(__('Please confirm your password again.'))->send();
                    $action->halt();
                }
            });
    }

    public static function field(): TextInput
    {
        return TextInput::make('confirm_password')
            ->label('Your password')
            ->helperText(__('This is a sensitive action. You will not be asked again for :minutes minutes.', ['minutes' => intdiv((int) config('security.password_confirmation_seconds'), 60)]))
            ->password()
            ->autocomplete('current-password')
            ->required()
            ->dehydrated(false)
            ->visible(fn () => ! app(PasswordConfirmation::class)->isRecent())
            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                if (! app(PasswordConfirmation::class)->confirm($value)) {
                    $fail(__('The password is incorrect.'));
                }
            });
    }
}
