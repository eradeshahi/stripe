<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Billing\Enums\InvoiceStatus;
use App\Filament\Exports\InvoiceExporter;
use App\Filament\Resources\Invoices\InvoiceDraftActions;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\ExportActions;
use App\Models\Invoice;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListInvoices extends ListRecords
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [ExportActions::csv(InvoiceExporter::class), InvoiceDraftActions::create()];
    }

    public function getTabs(): array
    {
        $status = fn (InvoiceStatus $status) => Tab::make(ucfirst($status->value))
            ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status))
            ->badge(fn () => Invoice::query()->where('status', $status)->count() ?: null);

        return [
            'all' => Tab::make(__('All')),
            'draft' => $status(InvoiceStatus::Draft),
            'open' => $status(InvoiceStatus::Open),
            'past_due' => Tab::make(__('Past due'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', InvoiceStatus::Open)->where(fn (Builder $q) => $q
                    ->where(fn (Builder $d) => $d->whereNotNull('dunning_started_at')->whereNull('dunning_ended_at'))
                    ->orWhere('due_date', '<', now()))),
            'paid' => $status(InvoiceStatus::Paid),
            'uncollectible' => $status(InvoiceStatus::Uncollectible),
            'void' => $status(InvoiceStatus::Void),
        ];
    }
}
