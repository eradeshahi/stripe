<?php

namespace App\Filament\Resources\Payments;

use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Billing\Support\Money;
use App\Filament\Support\BillingActions;
use App\Filament\Support\SensitiveAction;
use App\Models\Payment;
use App\Models\Refund;
use App\Security\PasswordConfirmation;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Refunds are references to money returned elsewhere; nothing here moves money. */
final class PaymentActions
{
    private const WATCH = ['refunded_amount', 'requires_refund_at'];

    public static function refundable(Payment $payment): int
    {
        return app(RefundRecorder::class)->refundable($payment);
    }

    /** Refunds of this status the merchant may change: all of them, except the gateway's own where it reports outcomes. */
    private static function changeable(Payment $payment, RefundStatus $status): HasMany
    {
        return $payment->refunds()->where('status', $status)
            ->when($payment->gatewayReportsRefunds(), fn ($q) => $q->where('issued_via', Refund::VIA_RECORDED));
    }

    public static function recordRefund(): Action
    {
        return Action::make('recordRefund')->label('Record refund')->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalDescription(__('Record a refund that was already made outside this system. No money is moved.'))
            ->visible(fn (Payment $record) => BillingActions::canWrite()
                && $record->isRefundable() && self::refundable($record) > 0)
            ->fillForm(fn (Payment $record) => ['amount' => BillingActions::majorAmount(self::refundable($record), $record->collectedCurrency()), 'status' => 'succeeded'])
            ->schema([
                TextInput::make('reference')->label('Refund reference')->required()->maxLength(255),
                TextInput::make('amount')->numeric()->minValue(0.01)->required()->helperText(__('Defaults to the full refundable amount.')),
                Select::make('status')->options(['succeeded' => __('Succeeded'), 'pending' => __('Pending')])->default('succeeded')->required(),
                Select::make('reason')->options([
                    'duplicate' => __('Duplicate'), 'fraudulent' => __('Fraudulent'), 'requested_by_customer' => __('Requested by customer'), 'other' => __('Other'),
                ]),
            ])
            ->action(fn (Payment $record, array $data) => BillingActions::run(
                'payment.refund_recorded',
                fn () => app(RefundRecorder::class)->record($record, array_filter([
                    'reference' => $data['reference'],
                    'amount' => Money::toMinor($data['amount'], $record->collectedCurrency()),
                    'status' => $data['status'],
                    'reason' => $data['reason'] ?? null,
                ], fn ($value) => $value !== null && $value !== '')),
                'Refund recorded', $record, self::WATCH,
            ));
    }

    public static function settleRefund(): Action
    {
        return Action::make('settleRefund')->label('Update pending refund')->icon(Heroicon::OutlinedArrowPath)->color('gray')
            ->visible(fn (Payment $record) => BillingActions::canWrite() && self::changeable($record, RefundStatus::Pending)->exists())
            ->schema(fn (Payment $record) => [
                Select::make('refund')->required()
                    ->options(fn () => self::changeable($record, RefundStatus::Pending)->pluck('reference', 'id')->all()),
                Select::make('status')->required()
                    ->options(['succeeded' => __('Succeeded'), 'failed' => __('Failed'), 'canceled' => __('Canceled')]),
            ])
            ->action(fn (Payment $record, array $data) => BillingActions::run(
                'payment.refund_updated',
                fn () => app(RefundRecorder::class)->report(
                    Refund::query()->where('payment_id', $record->id)->findOrFail($data['refund']),
                    RefundStatus::from($data['status']),
                ),
                'Refund updated', $record, self::WATCH,
            ));
    }

    /** A succeeded refund that bounced: any the merchant recorded, and gateway refunds where the gateway does not report outcomes (Zarinpal, SEP, platform). */
    public static function reverseRefund(): Action
    {
        return SensitiveAction::protect(Action::make('reverseRefund'), fn (Payment $record) => [
            Select::make('refund')->label('Refund')->required()
                ->options(fn () => self::changeable($record, RefundStatus::Succeeded)->pluck('reference', 'id')->all()),
            Select::make('status')->required()->default('failed')
                ->options(['failed' => __('Failed'), 'canceled' => __('Canceled')]),
        ])
            ->label('Reverse refund')->icon(Heroicon::OutlinedExclamationTriangle)->color('danger')
            ->modalDescription(__('Only when the refund did not reach the customer: the money counts as kept again and a credit note naming the refund turns that share into customer balance credit.'))
            ->visible(fn (Payment $record) => BillingActions::canWrite() && self::changeable($record, RefundStatus::Succeeded)->exists())
            ->action(fn (Payment $record, array $data) => BillingActions::run(
                'payment.refund_reversed',
                function () use ($record, $data): Refund {
                    app(PasswordConfirmation::class)->ensureRecent();

                    return app(RefundRecorder::class)->report(
                        Refund::query()->where('payment_id', $record->id)->where('status', RefundStatus::Succeeded)->findOrFail($data['refund']),
                        RefundStatus::from($data['status']),
                    );
                },
                'Refund reversed', $record, self::WATCH,
            ));
    }
}
