<?php

namespace App\Filament\Platform\Resources\AuditLogs;

use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Platform\Resources\AuditLogs\Pages\ListPlatformAuditLogs;
use App\Models\AuditLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Who did what in which account. The before/after payloads stay private to the tenant. */
class PlatformAuditLogResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = AuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $slug = 'audit-logs';

    protected static ?int $navigationSort = 20;

    public static function canViewAny(): bool
    {
        return Gate::allows('platform.admin');
    }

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
        return parent::getEloquentQuery()->withoutGlobalScopes()->with('account:id,name');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('account.name')->label('Account')->description(fn (AuditLog $r) => $r->account_id)->searchable(['account_id']),
                TextColumn::make('livemode')->label('Mode')->badge()->formatStateUsing(fn (bool $state) => $state ? __('Live') : __('Test')),
                TextColumn::make('user_email')->label('Actor')->searchable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('object_type')->label('Object'),
                TextColumn::make('object_id')->label('ID')->searchable(),
                TextColumn::make('ip')->label('IP')->toggleable(isToggledHiddenByDefault: true),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPlatformAuditLogs::route('/')];
    }
}
