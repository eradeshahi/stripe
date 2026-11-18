<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Money;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\SubscriptionSchedules\SubscriptionScheduleResource;
use App\Filament\Support\Currencies;
use App\Models\Price;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** @property Subscription $record */
class ViewSubscription extends ViewRecord
{
    protected static string $resource = SubscriptionResource::class;

    private const LIVE = [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid];

    private const PRORATION = ['create_prorations' => 'Prorate and add to the next invoice', 'always_invoice' => 'Prorate and invoice now', 'none' => 'Do not prorate'];

    private const FEEDBACK = [
        'customer_service' => 'Customer service', 'low_quality' => 'Low quality', 'missing_features' => 'Missing features',
        'switched_service' => 'Switched service', 'too_complex' => 'Too complex', 'too_expensive' => 'Too expensive',
        'unused' => 'Unused', 'other' => 'Other',
    ];

    protected function getHeaderActions(): array
    {
        return [
            $this->changePlanAction(),
            $this->endTrialAction(),
            $this->pauseCollectionAction(),
            $this->resumeCollectionAction(),
            $this->pauseAction(),
            $this->resumeAction(),
            $this->keepAction(),
            $this->cancelAction(),
            ActionGroup::make([
                $this->addItemAction(),
                $this->removeItemAction(),
                $this->applyDiscountAction(),
                $this->removeDiscountAction(),
                $this->billingThresholdAction(),
                $this->editMetadataAction(),
                $this->createScheduleAction(),
                $this->cancelOnDateAction(),
            ])->label(__('More'))->icon(Heroicon::OutlinedEllipsisVertical)->button()->color('gray'),
        ];
    }

    private function operator(): SubscriptionOperator
    {
        return app(SubscriptionOperator::class);
    }

    private function can(?callable $check = null): bool
    {
        return Gate::allows('billing.write') && ($check === null || $check($this->record));
    }

    private function done(bool $ok): void
    {
        if ($ok) {
            $this->record->refresh();
        }
    }

    private function endTrialAction(): Action
    {
        return Action::make('endTrial')->label('End trial now')->icon(Heroicon::OutlinedForward)->requiresConfirmation()
            ->modalDescription(__('Ends the trial immediately and bills the first period.'))
            ->visible(fn () => $this->can(fn (Subscription $s) => $s->status === SubscriptionStatus::Trialing && ! $s->schedule_id))
            ->action(fn () => $this->done($this->operator()->endTrialNow($this->record)));
    }

    private function cancelOnDateAction(): Action
    {
        return Action::make('cancelAt')->label('Cancel on a date')->icon(Heroicon::OutlinedCalendarDays)->color('danger')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ! $s->schedule_id))
            ->schema([
                DateTimePicker::make('cancel_at')->label('Cancel at')->required()->minDate(now()->addMinute()),
                Select::make('feedback')->options(array_map(__(...), self::FEEDBACK)),
                Textarea::make('comment')->maxLength(5000),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->cancelAt(
                $this->record,
                CarbonImmutable::parse($data['cancel_at']),
                $data['feedback'] ?? null,
                $data['comment'] ?? null,
            )));
    }

    private function applyDiscountAction(): Action
    {
        return Action::make('applyDiscount')->label('Apply coupon or promotion code')->icon(Heroicon::OutlinedTicket)
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ! $s->schedule_id))
            ->modalDescription(__('Replaces any discount currently applied to the whole subscription.'))
            ->schema([
                Select::make('discount')->label('Coupon or promotion code')->required()->searchable()
                    ->options(fn () => SubscriptionForm::discountOptions()),
            ])
            ->action(function (array $data): void {
                [$kind, $id] = explode(':', $data['discount'], 2);
                $this->done($this->operator()->applyDiscount($this->record, $kind === 'coupon' ? $id : null, $kind === 'promotion_code' ? $id : null));
            });
    }

    private function removeDiscountAction(): Action
    {
        return Action::make('removeDiscount')->label('Remove discount')->icon(Heroicon::OutlinedXMark)->color('gray')->requiresConfirmation()
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ! $s->schedule_id && $s->discounts()->subscriptionLevel()->exists()))
            ->action(fn () => $this->done($this->operator()->removeDiscount($this->record)));
    }

    private function addItemAction(): Action
    {
        return Action::make('addItem')->label('Add item')->icon(Heroicon::OutlinedPlus)
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && $s->items->isNotEmpty() && ! $s->schedule_id))
            ->schema([
                Select::make('price')->label('Price')->required()->searchable()->live()->options(fn () => $this->addablePrices()),
                TextInput::make('quantity')->integer()->minValue(1)->default(1)->required()
                    ->visible(fn (Get $get) => ! ($get('price') && Price::query()->find($get('price'))?->isMetered())),
                Select::make('proration')->label('Proration')->required()->default('create_prorations')->options(array_map(__(...), self::PRORATION)),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->addItem(
                $this->record,
                $data['price'],
                isset($data['quantity']) ? (int) $data['quantity'] : null,
                $data['proration'],
            )));
    }

    private function removeItemAction(): Action
    {
        return Action::make('removeItem')->label('Remove item')->icon(Heroicon::OutlinedMinus)->color('gray')
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && $s->items->count() > 1 && ! $s->schedule_id))
            ->schema([
                Select::make('item')->label('Item')->required()
                    ->options(fn () => $this->record->items->mapWithKeys(fn ($i) => [$i->id => $i->price->product->name.($i->quantity !== null ? " × {$i->quantity}" : ' '.__('(metered)'))])->all()),
                Select::make('proration')->label('Proration')->required()->default('create_prorations')->options(array_map(__(...), self::PRORATION)),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->removeItem($this->record, $data['item'], $data['proration'])));
    }

    private function billingThresholdAction(): Action
    {
        return Action::make('billingThreshold')->label('Billing threshold')->icon(Heroicon::OutlinedBanknotes)->color('gray')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ! $s->schedule_id))
            ->modalDescription(__('Invoices metered usage mid-period once it reaches the amount. Clear the amount to remove the threshold.'))
            ->fillForm(fn () => [
                'billing_threshold_amount' => (($t = $this->record->billing_thresholds) ? Currencies::fromMinor($t['amount_gte'], $this->record->currency) : null),
                'billing_threshold_reset' => (bool) ($this->record->billing_thresholds['reset_billing_cycle_anchor'] ?? false),
            ])
            ->schema(SubscriptionForm::thresholdFields())
            ->action(function (array $data): void {
                $minor = filled($data['billing_threshold_amount'] ?? null) ? Currencies::toMinor($data['billing_threshold_amount'], $this->record->currency) : null;

                $this->done($this->operator()->setBillingThresholds(
                    $this->record,
                    $minor > 0 ? ['amount_gte' => $minor, 'reset_billing_cycle_anchor' => (bool) ($data['billing_threshold_reset'] ?? false)] : null,
                ));
            });
    }

    private function editMetadataAction(): Action
    {
        return Action::make('editMetadata')->label('Edit metadata')->icon(Heroicon::OutlinedTag)->color('gray')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal()))
            ->fillForm(fn () => ['metadata' => $this->record->metadata ?? []])
            ->schema([KeyValue::make('metadata')->keyLabel(__('Key'))->valueLabel(__('Value'))])
            ->action(fn (array $data) => $this->done($this->operator()->updateMetadata(
                $this->record,
                array_map('strval', array_filter((array) ($data['metadata'] ?? []), fn ($v) => filled($v))),
            )));
    }

    private function createScheduleAction(): Action
    {
        return Action::make('createSchedule')->label('Create schedule')->icon(Heroicon::OutlinedQueueList)->color('gray')->requiresConfirmation()
            ->modalDescription(__('Wraps this subscription in a schedule so future phases can be planned. It is then managed by the schedule.'))
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true) && ! $s->schedule_id))
            ->action(function (): void {
                $schedule = $this->operator()->createSchedule($this->record);
                $this->done($schedule !== null);

                if ($schedule) {
                    $this->redirect(SubscriptionScheduleResource::getUrl('view', ['record' => $schedule]));
                }
            });
    }

    /** @return array<string, string> */
    private function addablePrices(): array
    {
        $reference = $this->record->items->first()?->price;
        $taken = $this->record->items->pluck('price_id')->all();

        if (! $reference) {
            return [];
        }

        return Price::query()->with('product')->where('active', true)->where('type', 'recurring')
            ->where('currency', $reference->currency)->whereNotIn('id', $taken)->limit(200)->get()
            ->filter(fn (Price $p) => $p->sameIntervalAs($reference))
            ->mapWithKeys(fn (Price $p) => [$p->id => SubscriptionForm::priceLabel($p)])->all();
    }

    private function cancelAction(): Action
    {
        return Action::make('cancel')->label('Cancel subscription')->icon(Heroicon::OutlinedXCircle)->color('danger')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal()))
            ->modalHeading(__('Cancel subscription'))
            ->schema([
                Radio::make('when')->label('Cancel')->required()->live()->default('period_end')
                    ->options(['period_end' => __('At the end of the current period'), 'now' => __('Immediately')]),
                Toggle::make('invoice_now')->label('Invoice unbilled usage and pending prorations now')
                    ->visible(fn (Get $get) => $get('when') === 'now')->live(),
                Toggle::make('prorate')->label('Credit the unused part of the period')
                    ->visible(fn (Get $get) => $get('when') === 'now' && $get('invoice_now')),
                Select::make('feedback')->options(array_map(__(...), self::FEEDBACK)),
                Textarea::make('comment')->maxLength(5000),
            ])
            ->action(function (array $data): void {
                $this->done($data['when'] === 'now'
                    ? $this->operator()->cancelNow($this->record, (bool) ($data['invoice_now'] ?? false), (bool) ($data['prorate'] ?? false), $data['feedback'] ?? null, $data['comment'] ?? null)
                    : $this->operator()->cancelAtPeriodEnd($this->record, $data['feedback'] ?? null, $data['comment'] ?? null));
            });
    }

    private function keepAction(): Action
    {
        return Action::make('keep')->label('Keep subscription')->icon(Heroicon::OutlinedArrowUturnLeft)->requiresConfirmation()
            ->modalDescription(__('Removes the scheduled cancellation.'))
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ($s->cancel_at_period_end || $s->cancel_at)))
            ->action(fn () => $this->done($this->operator()->keepSubscription($this->record)));
    }

    private function pauseCollectionAction(): Action
    {
        return Action::make('pauseCollection')->label('Pause payment collection')->icon(Heroicon::OutlinedPause)->color('warning')
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && ! $s->isCollectionPaused()))
            ->modalDescription(__('Periods keep renewing, but nothing is collected: new invoices follow the behavior below, and open invoices get no payment requests or dunning until collection resumes (the paused time does not count toward their grace or dunning).'))
            ->schema([
                Select::make('behavior')->label('Invoices created while paused')->required()->default('keep_as_draft')
                    ->options(['keep_as_draft' => __('Keep as draft'), 'mark_uncollectible' => __('Mark uncollectible'), 'void' => __('Void')]),
                DateTimePicker::make('resumes_at')->label('Resume automatically')->minDate(now()->addMinute())->helperText(__('Optional.')),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->pauseCollection(
                $this->record,
                $data['behavior'],
                filled($data['resumes_at'] ?? null) ? CarbonImmutable::parse($data['resumes_at']) : null,
            )));
    }

    private function resumeCollectionAction(): Action
    {
        return Action::make('resumeCollection')->label('Resume payment collection')->icon(Heroicon::OutlinedPlay)->requiresConfirmation()
            ->visible(fn () => $this->can(fn (Subscription $s) => $s->isCollectionPaused() && ! $s->status->isTerminal()))
            ->action(fn () => $this->done($this->operator()->resumeCollection($this->record)));
    }

    private function pauseAction(): Action
    {
        return Action::make('pause')->label('Pause subscription')->icon(Heroicon::OutlinedPause)->requiresConfirmation()
            ->modalDescription(function (): string {
                $credit = $this->operator()->pauseCredit($this->record);

                return __('Freezes the subscription until it is resumed: no renewals, invoices, payment requests or dunning (also on its open invoices).').' '
                    .($credit > 0
                        ? __('The unused time until :date is credited (:amount) and deducted from the first invoice after resume.', ['date' => LocalDate::format($this->record->current_period_end, 'j M Y H:i'), 'amount' => Money::format($credit, $this->record->currency)])
                        : __('Nothing is credited: the current period was not paid in advance.')).' '
                    .__('On resume a new billing period starts at that moment.');
            })
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true) && ! $s->schedule_id))
            ->schema([
                Toggle::make('credit')->label('Credit the unused time of the current period')->default(true),
                DateTimePicker::make('resumes_at')->label('Resume automatically')->minDate(now()->addMinute())->helperText(__('Optional.')),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->pause(
                $this->record,
                (bool) ($data['credit'] ?? true),
                filled($data['resumes_at'] ?? null) ? CarbonImmutable::parse($data['resumes_at']) : null,
            )));
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')->label('Resume subscription')->icon(Heroicon::OutlinedPlay)->requiresConfirmation()
            ->modalDescription(function (): string {
                ['amount' => $amount, 'credit' => $credit] = $this->operator()->resumePreview($this->record);
                $money = fn (int $value) => Money::format($value, $this->record->currency);

                return __('A new billing period starts now and an invoice for it is created immediately: :amount', ['amount' => $money($amount)])
                    .($credit > 0 ? ' '.__('minus the pause credit of :credit', ['credit' => $money($credit)]) : '')
                    .' '.__('(before discounts and tax). Open invoices that were frozen resume collection; the paused time does not count toward their grace or dunning.');
            })
            ->visible(fn () => $this->can(fn (Subscription $s) => $s->status === SubscriptionStatus::Paused))
            ->action(fn () => $this->done($this->operator()->resumePaused($this->record)));
    }

    private function changePlanAction(): Action
    {
        return Action::make('changePlan')->label('Change plan or quantity')->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && $s->items->isNotEmpty()))
            ->modalHeading(__('Change plan or quantity'))
            ->fillForm(fn () => [...$this->changeDefaults($this->record->items->first()->id), 'proration' => 'create_prorations'])
            ->schema([
                Select::make('item')->label('Item')->required()->live()
                    ->options(fn () => $this->record->items->mapWithKeys(fn ($i) => [$i->id => $i->price->product->name.($i->quantity !== null ? " × {$i->quantity}" : ' '.__('(metered)'))])->all())
                    ->afterStateUpdated(function ($state, Set $set) {
                        foreach ($this->changeDefaults($state) as $key => $value) {
                            $set($key, $value);
                        }
                    }),
                Select::make('price')->label('Price')->required()->live()->searchable()
                    ->options(fn (Get $get) => $this->priceOptions($get('item'))),
                TextInput::make('quantity')->integer()->minValue(0)->required()->live(onBlur: true)
                    ->visible(fn (Get $get) => ! $this->itemIsMetered($get('item'))),
                Select::make('proration')->label('Proration')->required()->live()->default('create_prorations')
                    ->options([
                        'create_prorations' => __('Prorate and add to the next invoice'),
                        'always_invoice' => __('Prorate and invoice now'),
                        'none' => __('Do not prorate'),
                    ]),
                View::make('filament.subscriptions.change-preview')
                    ->viewData(fn (Get $get) => ['preview' => $this->previewFor($get)]),
            ])
            ->action(function (array $data): void {
                $this->done($this->operator()->changeItem(
                    $this->record,
                    $data['item'],
                    $data['price'],
                    isset($data['quantity']) ? (int) $data['quantity'] : null,
                    $data['proration'],
                ));
            });
    }

    /** @return array<string, mixed> */
    private function changeDefaults(?string $itemId): array
    {
        $item = $this->record->items->firstWhere('id', $itemId);

        return ['item' => $itemId, 'price' => $item?->price_id, 'quantity' => $item?->quantity];
    }

    private function itemIsMetered(?string $itemId): bool
    {
        return (bool) $this->record->items->firstWhere('id', $itemId)?->price->isMetered();
    }

    /** @return array<string, string> */
    private function priceOptions(?string $itemId): array
    {
        $reference = $this->record->items->first()?->price;
        $taken = $this->record->items->where('id', '!=', $itemId)->pluck('price_id')->all();

        if (! $reference) {
            return [];
        }

        return Price::query()->with('product')->where('active', true)->where('type', 'recurring')
            ->where('currency', $reference->currency)->whereNotIn('id', $taken)->limit(200)->get()
            ->filter(fn (Price $p) => $p->sameIntervalAs($reference) && $p->isMetered() === (bool) $this->itemIsMetered($itemId))
            ->mapWithKeys(fn (Price $p) => [$p->id => trim("{$p->product->name} {$p->nickname}").' - '.($p->isMetered() ? __('metered') : Money::format($p->unit_amount, $p->currency)).' / '.$p->recurring_interval->value])
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function previewFor(Get $get): ?array
    {
        $item = $get('item');
        $price = $get('price');

        if (! $item || ! $price) {
            return null;
        }

        $quantity = $this->itemIsMetered($item) || $get('quantity') === null || $get('quantity') === '' ? null : (int) $get('quantity');

        return $this->operator()->previewChange($this->record, $item, $price, $quantity, $get('proration') ?? 'create_prorations');
    }
}
