<?php

namespace App\Billing\Exports;

use Filament\Actions\Exports\Jobs\PrepareCsvExport;

class TenantPrepareCsvExport extends PrepareCsvExport
{
    use InExportContext;

    public function handle(): void
    {
        $this->inExportContext(fn () => parent::handle());
    }

    public function getExportCsvJob(): string
    {
        return TenantExportCsv::class;
    }
}
