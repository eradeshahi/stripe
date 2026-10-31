<?php

namespace App\Filament\Resources\Invoices;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Services\DunningService;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Money;
use App\Filament\Resources\CreditNotes\CreditNoteActions;
use App\Filament\Support\BillingActions;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/** Invoice actions shared by the list rows and the detail page. Every mutation goes through InvoiceService. */
final class InvoiceActions
{
    private const WATCH = [
        'status', 'number', 'amount_due', 'amount_paid', 'amount_remaining', 'attempt_count', 'finalized_at', 'paid_at',
        'voided_at', 'marked_uncollectible_at', 'sent_at',
    ];

    /** @return list<Action> */
    public static function all(): array
    {
        return [
            ...InvoiceDraftActions::lineActions(),
            self::finalize(), self::markPaid(), self::paymentFailed(), self::requestPayment(), self::send(), self::void(), self::markUncollectible(),
            CreditNoteActions::create(),
            self::hostedPage(), self::pdf(),
        ];
    }

    private static function in(Invoice $invoice, InvoiceStatus ...$statuses): bool
    {
        return BillingActions::canWrite() && in_array($invoice->status, $statuses, true);
    }

    public static function finalize(): Action
    {
        return Action::make('finalize')->icon(Heroicon::OutlinedLockClosed)->requiresConfirmation()
            ->modalDescription(__('The invoice is numbered, the customer balance is applied and the invoice can no longer be edited.'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Draft))
            ->action(fn (Invoice $record) => BillingActions::run(
                'invoice.finalized',
                function () use ($record) {
                    // Same as POST /v1/invoices/{id}/finalize: payment is requested right away.
                    $finalized = app(InvoiceService::class)->finalize($record);
                    app(InvoiceService::class)->requestPayment($finalized);

                    return $finalized;
                },
                'Invoice finalized', $record, self::WATCH,
            ));
    }

    public static function markPaid(): Action
    {
        return Action::make('markPaid')->label('Mark paid')->icon(Heroicon::OutlinedCheckCircle)->color('success')
            ->modalHeading(__('Record a payment'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open, InvoiceStatus::Uncollectible))
            ->fillForm(fn (Invoice $record) => ['amount' => BillingActions::majorAmount($record->amount_remaining, $record->currency)])
            ->schema([
                Toggle::make('paid_out_of_band')->label('Paid outside the system (no reference)')->live(),
                TextInput::make('payment_reference')->label('Payment reference')->maxLength(255)
                    ->required(fn (Get $get) => ! $get('paid_out_of_band')),
                TextInput::make('amount')->label('Amount')->numeric()->minValue(0.01)->required()
                    ->helperText(__('Defaults to the amount remaining. Paying more credits the difference to the customer balance.')),
                DateTimePicker::make('paid_at')->maxDate(now()->addMinutes(5))->helperText(__('Optional, defaults to now.')),
            ])
            ->action(fn (Invoice $record, array $data) => BillingActions::run(
                'invoice.marked_paid',
                fn () => app(InvoiceService::class)->recordPayment($record, [
                    'reference' => filled($data['payment_reference'] ?? null) ? $data['payment_reference'] : null,
                    'amount' => Money::toMinor($data['amount'], $record->currency),
                    'out_of_band' => (bool) ($data['paid_out_of_band'] ?? false),
                    'paid_at' => filled($data['paid_at'] ?? null) ? CarbonImmutable::parse($data['paid_at']) : null,
                ]),
                'Payment recorded', $record, self::WATCH,
            ));
    }

    public static function paymentFailed(): Action
    {
        return Action::make('paymentFailed')->label('Record payment failure')->icon(Heroicon::OutlinedExclamationTriangle)->color('warning')
            ->modalDescription(__('Counts as a failed collection attempt and moves the invoice along the dunning schedule.'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open))
            ->schema([
                TextInput::make('failure_code')->maxLength(100)->default('payment_failed'),
                Textarea::make('failure_message')->maxLength(500)->rows(2),
            ])
            ->action(fn (Invoice $record, array $data) => BillingActions::run(
                'invoice.payment_failed',
                fn () => app(InvoiceService::class)->paymentFailed($record, ($data['failure_code'] ?? null) ?: null, ($data['failure_message'] ?? null) ?: null),
                'Payment failure recorded', $record, self::WATCH,
            ));
    }

    public static function requestPayment(): Action
    {
        return Action::make('requestPayment')->label('Request payment again')->icon(Heroicon::OutlinedBellAlert)->requiresConfirmation()
            ->modalDescription(__('Re-sends invoice.payment_requested now. The collection schedule is not changed.'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open) && $record->collection_method === CollectionMethod::ChargeAutomatically)
            ->action(fn (Invoice $record) => BillingActions::run(
                'invoice.payment_requested', fn () => app(DunningService::class)->requestNow($record), 'Payment requested', $record, self::WATCH,
            ));
    }

    public static function send(): Action
    {
        return Action::make('send')->icon(Heroicon::OutlinedPaperAirplane)->requiresConfirmation()
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open))
            ->action(fn (Invoice $record) => BillingActions::run(
                'invoice.sent', fn () => app(InvoiceService::class)->send($record), 'Invoice marked as sent', $record, self::WATCH,
            ));
    }

    public static function void(): Action
    {
        return Action::make('void')->icon(Heroicon::OutlinedXCircle)->color('danger')->requiresConfirmation()
            ->modalDescription(__('A voided invoice can never be paid. Any customer balance applied to it is returned.'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open, InvoiceStatus::Uncollectible))
            ->action(fn (Invoice $record) => BillingActions::run(
                'invoice.voided', fn () => app(InvoiceService::class)->void($record), 'Invoice voided', $record, self::WATCH,
            ));
    }

    public static function markUncollectible(): Action
    {
        return Action::make('markUncollectible')->label('Mark uncollectible')->icon(Heroicon::OutlinedNoSymbol)->color('gray')->requiresConfirmation()
            ->modalDescription(__('Stops collection. The invoice can still be paid later or voided.'))
            ->visible(fn (Invoice $record) => self::in($record, InvoiceStatus::Open))
            ->action(fn (Invoice $record) => BillingActions::run(
                'invoice.marked_uncollectible', fn () => app(InvoiceService::class)->markUncollectible($record), 'Invoice marked uncollectible', $record, self::WATCH,
            ));
    }

    public static function hostedPage(): Action
    {
        return Action::make('hostedPage')->label('Hosted page')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->visible(fn (Invoice $record) => $record->hostedUrl() !== null)
            ->url(fn (Invoice $record) => $record->hostedUrl(), shouldOpenInNewTab: true);
    }

    public static function pdf(): Action
    {
        return Action::make('pdf')->label('PDF')->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (Invoice $record) => $record->pdfUrl() !== null)
            ->url(fn (Invoice $record) => $record->pdfUrl(), shouldOpenInNewTab: true);
    }
}
