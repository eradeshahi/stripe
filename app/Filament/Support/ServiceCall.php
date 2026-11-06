<?php

namespace App\Filament\Support;

use App\Billing\Exceptions\BillingException;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/** Runs a billing service from a dashboard action and turns its refusals into notifications. */
final class ServiceCall
{
    public static function run(?Action $action, Closure $callback, ?string $success = null): mixed
    {
        try {
            $result = $callback();
        } catch (BillingException|ValidationException $e) {
            self::fail($action, self::message($e));
        }

        if ($success !== null) {
            Notification::make()->success()->title(__($success))->send();
        }

        return $result ?? null;
    }

    public static function message(BillingException|ValidationException $e): string
    {
        return $e instanceof ValidationException
            ? (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage())
            : $e->dashboardMessage();
    }

    public static function fail(?Action $action, string $message): void
    {
        Notification::make()->danger()->title(__('Action failed'))->body($message)->send();

        $action?->halt();
    }
}
