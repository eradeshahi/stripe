<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\QuoteActions;
use App\Filament\Resources\Quotes\QuoteResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewQuote extends ViewRecord
{
    protected static string $resource = QuoteResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Quote').' '.($this->getRecord()->number ?? 'draft');
    }

    protected function getHeaderActions(): array
    {
        return QuoteActions::all();
    }
}
