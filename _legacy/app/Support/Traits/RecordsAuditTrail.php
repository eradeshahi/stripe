<?php

declare(strict_types=1);

namespace App\Support\Traits;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

trait RecordsAuditTrail
{
    protected static function bootRecordsAuditTrail(): void
    {
        static::created(static function (Model $model): void {
            static::logChange($model, 'created', null, $model->getAttributes());
        });

        static::updated(static function (Model $model): void {
            static::logChange($model, 'updated', $model->getOriginal(), $model->getAttributes());
        });

        static::deleted(static function (Model $model): void {
            static::logChange($model, 'deleted', $model->getOriginal(), null);
        });
    }

    private static function logChange(Model $model, string $action, ?array $before, ?array $after): void
    {
        AuditLog::query()->create([
            'actor_type' => Auth::check() ? 'user' : 'system',
            'actor_id' => Auth::id(),
            'action' => $action,
            'entity_type' => $model::class,
            'entity_id' => $model->getKey(),
            'before_state' => $before,
            'after_state' => $after,
            'context' => [
                'request_id' => request()?->headers->get('X-Request-Id'),
                'ip' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ],
        ]);
    }
}

