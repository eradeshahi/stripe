<?php

namespace App\Filament\Resources\CreditNotes;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CreditNoteService;
use App\Billing\Support\Money;
use App\Filament\Support\BillingActions;
use App\Models\CreditNote;
use App\Models\Invoice;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Credit note actions. Creation works from an invoice page (the invoice is the action record) or from the list (pick one). */
final class CreditNoteActions
{
    private const CREDITABLE = [InvoiceStatus::Open, InvoiceStatus::Paid, InvoiceStatus::Uncollectible];

    public static function create(): Action
    {
        return Action::make('createCreditNote')->label('Create credit note')->icon(Heroicon::OutlinedReceiptRefund)
            ->modalHeading(__('Create credit note'))
            ->visible(fn (?Model $record) => BillingActions::canWrite()
                && ($record === null || ($record instanceof Invoice && in_array($record->status, self::CREDITABLE, true))))
            ->schema(fn (?Model $record) => [
                Select::make('invoice')->searchable()->required()->live()
                    ->visible(! $record instanceof Invoice)
                    ->getSearchResultsUsing(fn (string $search) => Invoice::query()
                        ->whereIn('status', self::CREDITABLE)
                        ->where(fn (Builder $q) => $q->whereLike('number', "%{$search}%")->orWhereLike('customer_email', "%{$search}%"))
                        ->limit(25)->get()
                        ->mapWithKeys(fn (Invoice $i) => [$i->id => self::label($i)])->all())
                    ->getOptionLabelUsing(fn (string $value) => ($i = Invoice::query()->find($value)) ? self::label($i) : $value),
                TextInput::make('amount')->numeric()->minValue(0.01)->required()
                    ->helperText(__('Total to credit, tax included. Cannot exceed what is left to credit on the invoice.')),
                Select::make('reason')->options([
                    'duplicate' => __('Duplicate'), 'fraudulent' => __('Fraudulent'), 'order_change' => __('Order change'),
                    'product_unsatisfactory' => __('Product unsatisfactory'),
                ]),
                Textarea::make('memo')->maxLength(5000)->rows(2),
                Select::make('destination')->label('Already-paid part goes to')->required()->live()
                    ->options(['balance' => __('Customer balance'), 'refund' => __('A refund made elsewhere (reference)'), 'out_of_band' => __('Settled outside the system')])
                    ->default('balance')
                    ->helperText(__('Only used for the part of the credit that the customer already paid.')),
                TextInput::make('refund_reference')->maxLength(255)
                    ->visible(fn (Get $get) => $get('destination') === 'refund')
                    ->required(fn (Get $get) => $get('destination') === 'refund'),
            ])
            ->action(function (?Model $record, array $data): void {
                $invoice = $record instanceof Invoice ? $record : Invoice::query()->find($data['invoice'] ?? '');

                if (! $invoice) {
                    Notification::make()->danger()->title(__('Invoice not found'))->send();

                    return;
                }

                BillingActions::run(
                    'credit_note.issued',
                    fn () => self::issue($invoice, $data),
                    'Credit note created',
                    $invoice,
                    ['status', 'amount_due', 'amount_remaining', 'pre_payment_credit_notes_amount', 'post_payment_credit_notes_amount'],
                );
            });
    }

    public static function void(): Action
    {
        return Action::make('void')->icon(Heroicon::OutlinedXCircle)->color('danger')->requiresConfirmation()
            ->modalDescription(__('The credited amount is added back to the amount due of the invoice.'))
            ->visible(fn (CreditNote $record) => BillingActions::canWrite() && $record->status === 'issued' && $record->post_payment_amount === 0)
            ->action(fn (CreditNote $record) => BillingActions::run(
                'credit_note.voided', fn () => app(CreditNoteService::class)->void($record), 'Credit note voided', $record, ['status', 'voided_at'],
            ));
    }

    /** @param  array<string, mixed>  $data */
    private static function issue(Invoice $invoice, array $data): CreditNote
    {
        $notes = app(CreditNoteService::class);
        $payload = array_filter([
            'amount' => Money::toMinor($data['amount'], $invoice->currency),
            'reason' => $data['reason'] ?? null,
            'memo' => $data['memo'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        // A flat amount credits what is still due first (as build() splits it); a preview would refuse the missing allocation.
        $post = max(0, $payload['amount'] - $invoice->fresh()->amount_remaining);

        if ($post > 0) {
            $payload += match ($data['destination'] ?? 'balance') {
                'refund' => ['refund_amount' => $post, 'refund_reference' => $data['refund_reference'] ?? throw BillingException::invalid('A refund reference is required.', 'refund_reference')],
                'out_of_band' => ['out_of_band_amount' => $post],
                default => ['credit_amount' => $post],
            };
        }

        return $notes->create($invoice, $payload);
    }

    private static function label(Invoice $invoice): string
    {
        return ($invoice->number ?? $invoice->id).' - '.($invoice->customer_email ?? $invoice->customer_id).' - '.Money::format($invoice->total, $invoice->currency);
    }
}
