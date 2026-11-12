<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Support\Locale;
use App\Filament\Resources\Events\EventResource;
use App\Models\CreditGrant;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerTaxId;
use App\Models\Discount;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Quote;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Events about the customer and about the objects it owns. Events carry no customer column, so the owned ids
 * are matched as subqueries on the indexed object_id.
 */
class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    private const OWNED = [
        Subscription::class, SubscriptionSchedule::class, Invoice::class, Payment::class, Quote::class, CreditNote::class,
        PaymentMethod::class, CreditGrant::class, CustomerTaxId::class, Discount::class,
    ];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Events and logs');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return true;
    }

    public function getRelationship(): HasMany
    {
        return $this->getOwnerRecord()->hasMany(Event::class, 'object_id');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function query(Customer $customer): Builder
    {
        return Event::query()
            ->where('created_at', '>=', now()->subDays((int) config('billing.webhooks.event_retention_days')))
            ->where(function (Builder $query) use ($customer): void {
                $query->where('object_id', $customer->getKey());

                foreach (self::OWNED as $model) {
                    $owned = $model === Discount::class ? Discount::withTrashed() : $model::query();
                    $query->orWhereIn('object_id', $owned->select('id')->where('customer_id', $customer->getKey()));
                }
            });
    }

    public static function eventUrl(Event $event): string
    {
        return EventResource::hasPage('view')
            ? EventResource::getUrl('view', ['record' => $event])
            : EventResource::getUrl('index', ['tableAction' => 'view', 'tableActionRecord' => $event->getKey()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => static::query($this->getOwnerRecord()))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(10)
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('type')->label('Event')->badge()->color('gray')->formatStateUsing(fn ($state) => Locale::value($state)),
                TextColumn::make('object_id')->label('Object')->copyable(),
                TextColumn::make('request_id')->label('API request')->placeholder('-')->copyable()->toggleable(),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Date')->localDateTime()->sortable(),
            ])
            ->recordUrl(fn (Event $event) => static::eventUrl($event))
            ->emptyStateHeading(__('No events'))
            ->emptyStateDescription(__('Events are kept for :days days.', ['days' => Locale::digits((int) config('billing.webhooks.event_retention_days'))]));
    }
}
