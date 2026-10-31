<?php

namespace App\Filament\Support;

use App\Billing\Exports\TenantPrepareCsvExport;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\Exporter;

/**
 * The CSV export button of a list page. It exports what the table shows (tab, filters, search), is open to every
 * role that can see the list, and runs as a queued job in the current account and mode (see TenantExport).
 */
final class ExportActions
{
    /** @param  class-string<Exporter>  $exporter */
    public static function csv(string $exporter): ExportAction
    {
        return ExportAction::make()
            ->exporter($exporter)
            ->formats([ExportFormat::Csv])
            ->job(TenantPrepareCsvExport::class)
            ->fileDisk('local')
            ->columnMapping(false)
            ->label('Export CSV');
    }
}
