<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Billing\Enums\SubscriptionStatus;
use App\Filament\Exports\SubscriptionExporter;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Support\ExportActions;
use App\Models\Subscription;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSubscriptions extends ListRecords
{
    protected static string $resource = SubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [ExportActions::csv(SubscriptionExporter::class), SubscriptionForm::action()];
    }

    public function getTabs(): array
    {
        $status = fn (SubscriptionStatus ...$statuses) => fn (Builder $query) => $query->whereIn('status', array_map(fn ($s) => $s->value, $statuses));
        $count = fn (?callable $scope) => fn () => ($scope ? $scope(Subscription::query()) : Subscription::query())->count();

        $tabs = [
            'all' => [null, null],
            'active' => [$status(SubscriptionStatus::Active), 'Active'],
            'trialing' => [$status(SubscriptionStatus::Trialing), 'Trialing'],
            'past_due' => [$status(SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid), 'Past due'],
            'paused' => [fn (Builder $query) => $query->where(fn ($w) => $w->where('status', SubscriptionStatus::Paused->value)->orWhereNotNull('pause_collection_behavior')), 'Paused'],
            'incomplete' => [$status(SubscriptionStatus::Incomplete), 'Incomplete'],
            'canceled' => [$status(SubscriptionStatus::Canceled, SubscriptionStatus::IncompleteExpired), 'Canceled'],
        ];

        $out = [];

        foreach ($tabs as $key => [$scope, $label]) {
            $tab = Tab::make(__($label ?? 'All'));

            if ($scope) {
                $tab->modifyQueryUsing($scope);
            }

            $out[$key] = $tab->badge($count($scope));
        }

        return $out;
    }
}
