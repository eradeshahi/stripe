<?php

namespace App\Filament\Resources\TaxRegistrations;

use App\Billing\Services\TaxRegistrationService;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\TaxRegistrations\Pages\ManageTaxRegistrations;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\TaxRegistration;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Where the merchant collects tax; automatic tax only charges in countries with an active registration. */
class TaxRegistrationResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = TaxRegistration::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 72;

    protected static ?string $navigationLabel = 'Tax registrations';

    protected static ?string $modelLabel = 'tax registration';

    protected static function writeAbility(): string
    {
        return 'settings.write';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('country')->badge()->searchable(),
                TextColumn::make('state')->placeholder('All')->searchable(),
                TextColumn::make('status')->badge()->state(fn (TaxRegistration $r) => $r->status())
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'scheduled' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('active_from')->dateTime(),
                TextColumn::make('expires_at')->dateTime()->placeholder('-'),
            ])
            ->recordActions([
                Action::make('expire')->label('Expire now')->icon('heroicon-o-stop-circle')->color('gray')->requiresConfirmation()
                    ->modalDescription(__('Automatic tax stops charging in this place right away.'))
                    ->visible(fn (TaxRegistration $record) => Gate::allows('settings.write') && $record->status() === 'active')
                    ->action(fn (TaxRegistration $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(TaxRegistrationService::class)->update($record, ['expires_at' => 'now']), 'Registration expired',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTaxRegistrations::route('/')];
    }
}
