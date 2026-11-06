<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Services\CreditGrantService;
use App\Filament\Support\Currencies;
use App\Filament\Support\ServiceCall;
use App\Models\CreditGrant;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class CreditGrantsRelationManager extends RelationManager
{
    protected static string $relationship = 'creditGrants';

    protected static ?string $title = 'Credit grants';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $write = fn () => Gate::allows('billing.write');
        $service = fn () => app(CreditGrantService::class);

        return $table
            ->defaultSort('created_at', 'desc')
            ->description(fn () => $this->balanceSummary())
            ->columns([
                TextColumn::make('name')->placeholder('-')->searchable(),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('scope')->label('Applies to')->formatStateUsing(fn (string $state) => $state === 'all' ? 'All lines' : 'Metered usage'),
                TextColumn::make('amount')->state(fn (CreditGrant $g) => Currencies::format($g->amount, $g->currency))->alignEnd(),
                TextColumn::make('remaining')->state(fn (CreditGrant $g) => Currencies::format($service()->remaining($g), $g->currency))->alignEnd(),
                TextColumn::make('priority')->alignEnd(),
                TextColumn::make('status')->badge()->state(fn (CreditGrant $g) => $this->status($g))
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'scheduled' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('effective_at')->dateTime()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('expires_at')->dateTime()->placeholder('Never'),
            ])
            ->headerActions([
                Action::make('grant')->label('Grant credit')->icon('heroicon-o-gift')->visible($write)
                    ->modalHeading('Grant billing credit')
                    ->schema([
                        TextInput::make('name')->maxLength(100),
                        Select::make('currency')->options(Currencies::options())->required()->searchable()
                            ->default(fn () => $this->customer()->currency ?? Currencies::default()),
                        TextInput::make('amount')->numeric()->minValue(0.01)->required()->helperText('In major units, e.g. 50.00'),
                        Select::make('category')->options(['promotional' => 'Promotional', 'paid' => 'Paid'])->default('promotional')->required(),
                        Select::make('scope')->label('Applies to')->options(['metered' => 'Metered usage', 'all' => 'All invoice lines'])->default('metered')->required(),
                        TextInput::make('priority')->integer()->minValue(0)->maxValue(100)->default(50)->required()->helperText('Lower numbers are used first.'),
                        DateTimePicker::make('effective_at')->helperText('Leave empty to start now.'),
                        DateTimePicker::make('expires_at')->minDate(now()->addMinute())->helperText('Leave empty for no expiry.'),
                    ])
                    ->action(function (array $data, Action $action): void {
                        $minor = Currencies::toMinor($data['amount'], $data['currency']);

                        if ($minor === null || $minor < 1) {
                            ServiceCall::fail($action, 'Enter an amount greater than zero.');

                            return;
                        }

                        ServiceCall::run($action, fn () => app(CreditGrantService::class)->create($this->customer(), [
                            'amount' => $minor,
                            'currency' => $data['currency'],
                            'category' => $data['category'],
                            'scope' => $data['scope'],
                            'priority' => (int) $data['priority'],
                            'name' => filled($data['name'] ?? null) ? $data['name'] : null,
                            'effective_at' => filled($data['effective_at'] ?? null) ? CarbonImmutable::parse($data['effective_at']) : null,
                            'expires_at' => filled($data['expires_at'] ?? null) ? CarbonImmutable::parse($data['expires_at']) : null,
                        ]), 'Credit granted');
                    }),
            ])
            ->recordActions([
                Action::make('expire')->icon('heroicon-o-clock')->color('gray')->requiresConfirmation()
                    ->modalDescription('Ends the grant now; the unused balance is written off.')
                    ->visible(fn (CreditGrant $g) => Gate::allows('billing.write') && ! $g->isVoided() && ! $g->isExpired())
                    ->action(fn (CreditGrant $g, Action $action) => ServiceCall::run($action, fn () => $service()->expire($g), 'Credit grant expired')),
                Action::make('void')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                    ->modalDescription('Removes the unused balance. Credits already applied to invoices stay applied.')
                    ->visible(fn (CreditGrant $g) => Gate::allows('billing.write') && ! $g->isVoided())
                    ->action(fn (CreditGrant $g, Action $action) => ServiceCall::run($action, fn () => $service()->void($g), 'Credit grant voided')),
            ])
            ->emptyStateHeading('No credit grants');
    }

    private function customer(): Customer
    {
        return $this->getOwnerRecord();
    }

    private function status(CreditGrant $grant): string
    {
        return match (true) {
            $grant->isVoided() => 'voided',
            $grant->isExpired() => 'expired',
            $grant->effective_at->isFuture() => 'scheduled',
            default => 'active',
        };
    }

    private function balanceSummary(): string
    {
        $balances = app(CreditGrantService::class)->summary($this->customer());

        return $balances === []
            ? 'Credit balance: none'
            : 'Credit balance: '.collect($balances)->map(fn (array $b) => Currencies::format($b['available'], $b['currency'])
                .($b['ledger'] !== $b['available'] ? ' available, '.Currencies::format($b['ledger'], $b['currency']).' including future grants' : ' available'))->implode(' | ');
    }
}
