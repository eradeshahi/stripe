<?php

namespace App\Filament\Resources\CreditNotes\Pages;

use App\Filament\Resources\CreditNotes\CreditNoteActions;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Models\CreditNote;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class ViewCreditNote extends ViewRecord
{
    protected static string $resource = CreditNoteResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Credit note :number', ['number' => $this->getRecord()->number ?? $this->getRecord()->id]);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreditNoteActions::void(),
            Action::make('pdf')->label('PDF')->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (CreditNote $record) => $record->pdfUrl() !== null)
                ->url(fn (CreditNote $record) => $record->pdfUrl(), shouldOpenInNewTab: true),
        ];
    }
}
