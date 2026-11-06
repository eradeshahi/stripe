<?php

namespace App\Filament\Support;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\AuditLogger;
use App\Billing\Support\Money;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/** Runs a dashboard mutation through a billing service: write-role check, domain errors as notifications, audit entry. */
final class BillingActions
{
    /**
     * @param  Closure(): (Model|null)  $mutate  calls a billing service; may return the object it created or changed
     * @param  list<string>  $watch  attributes of $subject recorded before and after
     */
    public static function run(string $auditAction, Closure $mutate, string $success, ?Model $subject = null, array $watch = []): bool
    {
        abort_unless(Gate::allows('billing.write'), 403);

        $before = $subject ? Arr::only($subject->getAttributes(), $watch) : null;

        try {
            $result = $mutate();
        } catch (BillingException $e) {
            Notification::make()->danger()->title($e->dashboardMessage())->send();

            return false;
        }

        $after = $subject ? Arr::only($subject->refresh()->getAttributes(), $watch) : null;
        app(AuditLogger::class)->record($auditAction, $result ?? $subject, $before, $after);
        Notification::make()->success()->title(__($success))->send();

        return true;
    }

    public static function canWrite(): bool
    {
        return Gate::allows('billing.write');
    }

    public static function majorAmount(int $minor, string $currency): string
    {
        $digits = Money::digits($currency);

        return number_format($minor / (10 ** $digits), $digits, '.', '');
    }
}
