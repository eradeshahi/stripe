<?php

namespace App\Filament\Resources\SubscriptionSchedules\Pages;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\ScheduleManager;
use App\Filament\Resources\SubscriptionSchedules\SubscriptionScheduleResource;
use App\Models\SubscriptionSchedule;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** @property SubscriptionSchedule $record */
class ViewSubscriptionSchedule extends ViewRecord
{
    protected static string $resource = SubscriptionScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('release')->label('Release schedule')->icon(Heroicon::OutlinedLockOpen)
                ->modalDescription(__('The subscription keeps running with the current phase settings and no further phases are applied.'))
                ->visible(fn () => Gate::allows('billing.write') && $this->record->status === SubscriptionSchedule::ACTIVE)
                ->requiresConfirmation()
                ->action(fn () => $this->run('released', 'Schedule released', fn (ScheduleManager $m, SubscriptionSchedule $s) => $m->release($s))),
            Action::make('cancel')->label('Cancel schedule')->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->modalDescription(__('Cancels the schedule and the subscription it manages.'))
                ->visible(fn () => Gate::allows('billing.write') && $this->record->isUpdatable())
                ->schema([
                    Toggle::make('invoice_now')->label('Invoice unbilled usage now')->default(true),
                    Toggle::make('prorate')->label('Credit the unused part of the period')->default(true),
                ])
                ->action(fn (array $data) => $this->run('canceled', 'Schedule canceled', fn (ScheduleManager $m, SubscriptionSchedule $s) => $m->cancel($s, (bool) $data['invoice_now'], (bool) $data['prorate']))),
        ];
    }

    /** @param  Closure(ScheduleManager, SubscriptionSchedule): SubscriptionSchedule  $change */
    private function run(string $action, string $success, Closure $change): void
    {
        abort_unless(Gate::allows('billing.write'), 403);

        $schedule = SubscriptionSchedule::query()->findOrFail($this->record->getKey());
        $before = ['status' => $schedule->status, 'subscription' => $schedule->subscription_id];

        try {
            $updated = $change(app(ScheduleManager::class), $schedule);
        } catch (BillingException $e) {
            Notification::make()->danger()->title($e->dashboardMessage())->send();

            return;
        }

        app(AuditLogger::class)->record("subscription_schedule.{$action}", $updated, $before, ['status' => $updated->status]);
        Notification::make()->success()->title($success)->send();
        $this->record->refresh();
    }
}
