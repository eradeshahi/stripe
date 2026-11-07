<?php

namespace App\Filament\Platform\Resources\Accounts;

use App\Billing\Enums\UserRole;
use App\Billing\Services\PlatformAccounts;
use App\Billing\Support\Money;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Platform\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Support\SensitiveAction;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Subscription;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/** Account-level aggregates only: no tenant record is ever loaded here (privacy). */
class AccountResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Accounts';

    protected static ?int $navigationSort = 10;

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
        $count = fn (string $model, string $table, bool $live) => $model::withoutGlobalScopes()
            ->selectRaw('count(*)')->whereColumn("{$table}.account_id", 'accounts.id')->where("{$table}.livemode", $live);
        $owner = fn (string $column) => User::query()->select($column)->whereColumn('users.account_id', 'accounts.id')
            ->where('role', UserRole::Owner)->orderBy('id')->limit(1);

        return parent::getEloquentQuery()
            ->select('accounts.*')
            ->selectSub($owner('name'), 'owner_name')
            ->selectSub($owner('email'), 'owner_email')
            ->selectSub($count(Customer::class, 'customers', true), 'live_customers')
            ->selectSub($count(Customer::class, 'customers', false), 'test_customers')
            ->selectSub($count(Subscription::class, 'subscriptions', true), 'live_subscriptions')
            ->selectSub($count(Subscription::class, 'subscriptions', false), 'test_subscriptions');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Account $r) => $r->id),
                TextColumn::make('owner_name')->label('Owner')->description(fn (Account $r) => $r->owner_email),
                TextColumn::make('created_at')->label('Created')->dateTime()->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => __($state))
                    ->state(fn (Account $r) => match (true) {
                        $r->isSuspended() => 'Suspended',
                        $r->live_enabled => 'Live enabled',
                        $r->live_requested_at !== null => 'Live requested',
                        default => 'Test only',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Suspended' => 'danger', 'Live enabled' => 'success', 'Live requested' => 'warning', default => 'gray',
                    }),
                TextColumn::make('customers')->state(fn (Account $r) => "{$r->live_customers} live / {$r->test_customers} test"),
                TextColumn::make('subscriptions')->state(fn (Account $r) => "{$r->live_subscriptions} live / {$r->test_subscriptions} test"),
                TextColumn::make('mrr')->label('Live MRR')->placeholder('-')->tooltip('From the metrics snapshot, refreshed every 10 minutes.')
                    ->state(function (Account $r, TextColumn $column) {
                        $mrr = $column->getLivewire()->liveMrrOf($r);

                        return $mrr === [] ? null : collect($mrr)->map(fn (int $amount, string $currency) => Money::format($amount, $currency))->implode(', ');
                    }),
            ])
            ->filters([
                Filter::make('live_requested')->label('Live access requested')
                    ->query(fn (Builder $q) => $q->where('live_enabled', false)->whereNotNull('live_requested_at')),
                Filter::make('live_enabled')->label('Live enabled')->query(fn (Builder $q) => $q->where('live_enabled', true)),
                Filter::make('suspended')->query(fn (Builder $q) => $q->whereNotNull('suspended_at')),
            ])
            ->recordActions([
                SensitiveAction::protect(Action::make('approveLive'))->label('Approve live')->icon(Heroicon::OutlinedCheckBadge)->color('success')
                    ->requiresConfirmation()->visible(fn (Account $r) => ! $r->live_enabled)
                    ->action(fn (Account $record) => app(PlatformAccounts::class)->approveLive(Auth::user(), $record)),
                SensitiveAction::protect(Action::make('revokeLive'))->label('Revoke live')->icon(Heroicon::OutlinedLockClosed)->color('warning')
                    ->requiresConfirmation()->modalDescription(__('Live API keys stop working and live mode is locked until approved again.'))
                    ->visible(fn (Account $r) => $r->live_enabled)
                    ->action(fn (Account $record) => app(PlatformAccounts::class)->revokeLive(Auth::user(), $record)),
                SensitiveAction::protect(Action::make('suspend'), [Textarea::make('reason')->maxLength(500)])->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->visible(fn (Account $r) => ! $r->isSuspended())
                    ->modalDescription('API keys are rejected with 403 and the dashboard becomes read-only. Renewals and webhooks continue.')
                    ->action(fn (Account $record, array $data) => app(PlatformAccounts::class)->suspend(Auth::user(), $record, $data['reason'] ?? null)),
                SensitiveAction::protect(Action::make('unsuspend'))->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()->visible(fn (Account $r) => $r->isSuspended())
                    ->action(fn (Account $record) => app(PlatformAccounts::class)->unsuspend(Auth::user(), $record)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAccounts::route('/')];
    }
}
