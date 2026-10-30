<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\Money;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Price;
use App\Models\Subscription;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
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

    private const FEEDBACK = [
        'customer_service' => 'Customer service', 'low_quality' => 'Low quality', 'missing_features' => 'Missing features',
        'switched_service' => 'Switched service', 'too_complex' => 'Too complex', 'too_expensive' => 'Too expensive',
        'unused' => 'Unused', 'other' => 'Other',
    ];

    protected function getHeaderActions(): array
    {
        return [
            $this->changePlanAction(),
            $this->pauseCollectionAction(),
            $this->resumeCollectionAction(),
            $this->resumeAction(),
            $this->keepAction(),
            $this->cancelAction(),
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

    private function cancelAction(): Action
    {
        return Action::make('cancel')->label('Cancel subscription')->icon(Heroicon::OutlinedXCircle)->color('danger')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal()))
            ->modalHeading('Cancel subscription')
            ->schema([
                Radio::make('when')->label('Cancel')->required()->live()->default('period_end')
                    ->options(['period_end' => 'At the end of the current period', 'now' => 'Immediately']),
                Toggle::make('invoice_now')->label('Invoice unbilled usage and pending prorations now')
                    ->visible(fn (Get $get) => $get('when') === 'now')->live(),
                Toggle::make('prorate')->label('Credit the unused part of the period')
                    ->visible(fn (Get $get) => $get('when') === 'now' && $get('invoice_now')),
                Select::make('feedback')->options(self::FEEDBACK),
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
            ->modalDescription('Removes the scheduled cancellation.')
            ->visible(fn () => $this->can(fn (Subscription $s) => ! $s->status->isTerminal() && ($s->cancel_at_period_end || $s->cancel_at)))
            ->action(fn () => $this->done($this->operator()->keepSubscription($this->record)));
    }

    private function pauseCollectionAction(): Action
    {
        return Action::make('pauseCollection')->label('Pause payment collection')->icon(Heroicon::OutlinedPause)->color('warning')
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && ! $s->isCollectionPaused()))
            ->schema([
                Select::make('behavior')->label('Invoices created while paused')->required()->default('keep_as_draft')
                    ->options(['keep_as_draft' => 'Keep as draft', 'mark_uncollectible' => 'Mark uncollectible', 'void' => 'Void']),
                DateTimePicker::make('resumes_at')->label('Resume automatically')->minDate(now()->addMinute())->helperText('Optional.'),
            ])
            ->action(fn (array $data) => $this->done($this->operator()->pauseCollection(
                $this->record,
                $data['behavior'],
                filled($data['resumes_at'] ?? null) ? \Carbon\CarbonImmutable::parse($data['resumes_at']) : null,
            )));
    }

    private function resumeCollectionAction(): Action
    {
        return Action::make('resumeCollection')->label('Resume payment collection')->icon(Heroicon::OutlinedPlay)->requiresConfirmation()
            ->visible(fn () => $this->can(fn (Subscription $s) => $s->isCollectionPaused() && ! $s->status->isTerminal()))
            ->action(fn () => $this->done($this->operator()->resumeCollection($this->record)));
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')->label('Resume subscription')->icon(Heroicon::OutlinedPlay)->requiresConfirmation()
            ->visible(fn () => $this->can(fn (Subscription $s) => $s->status === SubscriptionStatus::Paused))
            ->action(fn () => $this->done($this->operator()->resumePaused($this->record)));
    }

    private function changePlanAction(): Action
    {
        return Action::make('changePlan')->label('Change plan or quantity')->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn () => $this->can(fn (Subscription $s) => in_array($s->status, self::LIVE, true) && $s->items->isNotEmpty()))
            ->modalHeading('Change plan or quantity')
            ->fillForm(fn () => $this->changeDefaults($this->record->items->first()->id))
            ->schema([
                Select::make('item')->label('Item')->required()->live()
                    ->options(fn () => $this->record->items->mapWithKeys(fn ($i) => [$i->id => $i->price->product->name.($i->quantity !== null ? " × {$i->quantity}" : ' (metered)')])->all())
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
                        'create_prorations' => 'Prorate and add to the next invoice',
                        'always_invoice' => 'Prorate and invoice now',
                        'none' => 'Do not prorate',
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
            ->mapWithKeys(fn (Price $p) => [$p->id => trim("{$p->product->name} {$p->nickname}").' - '.($p->isMetered() ? 'metered' : Money::format($p->unit_amount, $p->currency)).' / '.$p->recurring_interval->value])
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
