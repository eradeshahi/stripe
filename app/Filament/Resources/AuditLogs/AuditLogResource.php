<?php

namespace App\Filament\Resources\AuditLogs;

use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\AuditLogs\Pages\ManageAuditLogs;
use App\Filament\Support\NavGroups;
use App\Models\AuditLog;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class AuditLogResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = AuditLog::class;

    /** Before/after values, member emails, IPs and sign-in events: for the people who manage the account. */
    public static function canAccess(): bool
    {
        return Gate::allows('settings.write');
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Audit log';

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

    public static function infolist(Schema $schema): Schema
    {
        $json = fn ($state) => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '-';

        return $schema->components([
            TextEntry::make('action'),
            TextEntry::make('user_email')->label('User'),
            TextEntry::make('object_id')->label('Object'),
            TextEntry::make('before')->formatStateUsing($json)->fontFamily('mono'),
            TextEntry::make('after')->formatStateUsing($json)->fontFamily('mono'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->localDateTime()->sortable(),
                TextColumn::make('user_email')->label('User')->searchable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('object_type')->label('Object'),
                TextColumn::make('object_id')->label('ID')->searchable()->copyable(),
                TextColumn::make('ip')->label('IP')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAuditLogs::route('/')];
    }
}
