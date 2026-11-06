<?php

namespace App\Billing\Exports;

use Filament\Actions\Exports\Jobs\ExportCsv;

class TenantExportCsv extends ExportCsv
{
    use InExportContext;

    public function handle(): void
    {
        $this->inExportContext(fn () => parent::handle());
    }
}
