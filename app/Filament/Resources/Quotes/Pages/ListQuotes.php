<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\QuoteActions;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListQuotes extends ListRecords
{
    protected static string $resource = QuoteResource::class;

    protected function getHeaderActions(): array
    {
        return [QuoteActions::create()];
    }

    public function getTabs(): array
    {
        $status = fn (string $status) => Tab::make(ucfirst($status))
            ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status))
            ->badge(fn () => Quote::query()->where('status', $status)->count() ?: null);

        return [
            'all' => Tab::make('All'),
            'draft' => $status('draft'),
            'open' => $status('open'),
            'accepted' => $status('accepted'),
            'canceled' => $status('canceled'),
        ];
    }
}
