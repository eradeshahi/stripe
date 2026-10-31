<?php

namespace App\Billing\Exports;

use App\Billing\Support\BillingContext;
use Filament\Actions\Exports\Models\Export;
use LogicException;

/**
 * Filament's export row plus the account and mode it was requested in. Export jobs run on a queue worker with no
 * billing context; TenantPrepareCsvExport and TenantExportCsv re-establish it from these two columns.
 * Bound over Filament's Export in AppServiceProvider.
 */
class TenantExport extends Export
{
    protected $table = 'exports';

    protected static function booted(): void
    {
        static::creating(function (self $export): void {
            $context = app(BillingContext::class);

            if (! $context->active()) {
                throw new LogicException('An export needs an active billing context.');
            }

            $export->account_id = $context->accountId();
            $export->livemode = $context->livemode();
        });
    }

    protected function casts(): array
    {
        return parent::casts() + ['livemode' => 'boolean'];
    }
}
