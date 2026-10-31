<?php

namespace App\Filament\Resources\RequestLogs;

use App\Billing\Support\Locale;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\RequestLogs\Pages\ManageRequestLogs;
use App\Filament\Support\NavGroups;
use App\Models\RequestLog;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class RequestLogResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = RequestLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Request logs';

    protected static ?string $modelLabel = 'request log';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forCurrentContext();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('id')->label('Request ID')->copyable(),
            TextEntry::make('created_at')->localDateTime(),
            TextEntry::make('method')->badge(),
            TextEntry::make('path'),
            TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (int $state) => self::statusColor($state)),
            TextEntry::make('duration_ms')->label('Duration')->suffix(' ms'),
            TextEntry::make('api_key_prefix')->label('API key')->placeholder('-'),
            TextEntry::make('idempotency_key')->placeholder('-'),
            TextEntry::make('error_type')->placeholder('-'),
            TextEntry::make('ip')->label('IP')->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->localDateTime()->sortable(),
                TextColumn::make('method')->badge(),
                TextColumn::make('path')->searchable()->limit(50),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->sortable()->color(fn (int $state) => self::statusColor($state)),
                TextColumn::make('duration_ms')->label('Duration')->suffix(' ms')->sortable(),
                TextColumn::make('api_key_prefix')->label('API key')->placeholder('-')->toggleable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('method')->options(['GET' => __('GET'), 'POST' => __('POST'), 'DELETE' => __('DELETE')]),
                SelectFilter::make('outcome')->options(['2xx' => __('Succeeded (2xx)'), '4xx' => __('Client errors (4xx)'), '5xx' => __('Server errors (5xx)')])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        '2xx' => $query->whereBetween('status', [200, 299]),
                        '4xx' => $query->whereBetween('status', [400, 499]),
                        '5xx' => $query->where('status', '>=', 500),
                        default => $query,
                    }),
            ])
            ->recordActions([ViewAction::make()]);
    }

    private static function statusColor(int $status): string
    {
        return match (true) {
            $status >= 500 => 'danger',
            $status >= 400 => 'warning',
            default => 'success',
        };
    }

    public static function getPages(): array
    {
        return ['index' => ManageRequestLogs::route('/')];
    }
}
