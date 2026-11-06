<?php

namespace App\Filament\Resources\CreditNotes\Pages;

use App\Filament\Exports\CreditNoteExporter;
use App\Filament\Resources\CreditNotes\CreditNoteActions;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Filament\Support\ExportActions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCreditNotes extends ListRecords
{
    protected static string $resource = CreditNoteResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('All')),
            'issued' => Tab::make(__('Issued'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'issued')),
            'void' => Tab::make(__('Void'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'void')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [ExportActions::csv(CreditNoteExporter::class), CreditNoteActions::create()];
    }
}
