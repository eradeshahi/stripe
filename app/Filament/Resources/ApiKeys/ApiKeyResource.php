<?php

namespace App\Filament\Resources\ApiKeys;

use App\Billing\Support\BillingContext;
use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Filament\Support\NavGroups;
use App\Filament\Support\SensitiveAction;
use App\Models\ApiKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use UnitEnum;

class ApiKeyResource extends Resource
{
    protected static ?string $model = ApiKey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::DEVELOPERS;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'API keys';

    protected static ?string $modelLabel = 'API key';

    public static function canViewAny(): bool
    {
        return Gate::allows('developers.write');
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
        $context = app(BillingContext::class);

        return parent::getEloquentQuery()
            ->where('account_id', $context->accountId() ?? '')
            ->where('livemode', $context->livemode());
    }

    /** Resources a restricted key can be scoped to, read from the route table so it never drifts. */
    public static function scopeResources(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn ($route) => $route->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'billing.scope:'))
            ->map(fn (string $m) => explode(',', Str::after($m, 'billing.scope:'))[0])
            ->unique()->sort()->values()->all();
    }

    public static function createForm(): array
    {
        $levels = ['none' => 'None', 'read' => 'Read', 'write' => 'Write'];

        return [
            TextInput::make('name')->required()->maxLength(100),
            Select::make('type')->options(['secret' => 'Secret key (full access)', 'restricted' => 'Restricted key'])
                ->default('secret')->required()->live(),
            Fieldset::make('Permissions')->columns(2)->visible(fn (Get $get) => $get('type') === 'restricted')
                ->schema(array_map(
                    fn (string $r) => Select::make("scopes.{$r}")->label($r)->options($levels)->default('none')->required(),
                    static::scopeResources(),
                )),
            DateTimePicker::make('expires_at')->label('Expires')->minDate(now())->helperText('Optional.'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->placeholder('Unnamed')->searchable(),
                TextColumn::make('type')->badge(),
                TextColumn::make('token')->state(fn (ApiKey $r) => $r->redacted())->fontFamily('mono'),
                TextColumn::make('status')->badge()
                    ->state(fn (ApiKey $r) => match (true) {
                        $r->revoked_at !== null => 'Revoked',
                        ! $r->isUsable() => 'Expired',
                        $r->expires_at !== null => 'Expiring',
                        default => 'Active',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Active' => 'success', 'Expiring' => 'warning', default => 'gray',
                    }),
                TextColumn::make('last_used_at')->since()->placeholder('Never'),
                TextColumn::make('expires_at')->dateTime()->placeholder('-'),
                TextColumn::make('created_at')->dateTime(),
            ])
            ->recordActions([
                SensitiveAction::protect(Action::make('roll'), [
                    Select::make('expire_in_hours')->label('Expire the old key')
                        ->options([0 => 'Immediately', 1 => 'In 1 hour', 24 => 'In 24 hours', 168 => 'In 7 days'])
                        ->default(24)->required(),
                ])->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (ApiKey $r) => $r->isUsable())
                    ->action(function (ApiKey $record, array $data, $livewire): void {
                        $new = app(ApiKeyManager::class)->roll($record, (int) $data['expire_in_hours']);

                        $livewire->replaceMountedAction('reveal', ['key' => $new->plaintext]);
                    }),
                SensitiveAction::protect(Action::make('revoke'))->icon(Heroicon::OutlinedNoSymbol)->color('danger')->requiresConfirmation()
                    ->modalDescription('Requests using this key will fail immediately.')
                    ->visible(fn (ApiKey $r) => $r->revoked_at === null)
                    ->action(fn (ApiKey $record) => app(ApiKeyManager::class)->revoke($record)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageApiKeys::route('/')];
    }
}
