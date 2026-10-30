<?php

namespace App\Billing\Support;

use App\Models\Account;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Tenant isolation by construction: every query is limited to the active account + mode, every write
 * needs an active context and must target that same account + mode, rows can never be moved, and
 * foreign keys must point at rows of the same account + mode (TenantReferences).
 * Use withoutGlobalScopes() only in code that explicitly re-establishes the context (webhook delivery, pruning).
 */
trait BelongsToAccount
{
    public static function bootBelongsToAccount(): void
    {
        static::addGlobalScope(new AccountScope);

        static::creating(function (Model $model): void {
            $context = self::requireBillingContext($model);

            $model->account_id ??= $context->accountId();
            $model->livemode ??= $context->livemode();

            self::assertInBillingContext($model, $context);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty(['account_id', 'livemode'])) {
                throw new LogicException(class_basename($model).' cannot be moved to another account or mode.');
            }

            self::assertInBillingContext($model, self::requireBillingContext($model));
        });

        static::saving(function (Model $model): void {
            TenantReferences::assert($model, self::requireBillingContext($model));
        });

        static::deleting(function (Model $model): void {
            self::assertInBillingContext($model, self::requireBillingContext($model));
        });
    }

    public function initializeBelongsToAccount(): void
    {
        $this->mergeCasts(['livemode' => 'boolean']);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    private static function requireBillingContext(Model $model): BillingContext
    {
        $context = app(BillingContext::class);

        if (! $context->active()) {
            throw new LogicException(class_basename($model).' cannot be written without an active billing context.');
        }

        return $context;
    }

    private static function assertInBillingContext(Model $model, BillingContext $context): void
    {
        $original = $model->exists ? $model->getRawOriginal('account_id') : $model->account_id;
        $livemode = $model->exists ? (bool) $model->getRawOriginal('livemode') : (bool) $model->livemode;

        if ($original !== $context->accountId() || $livemode !== $context->livemode()) {
            throw new LogicException(class_basename($model).' does not belong to the active account and mode.');
        }
    }
}
