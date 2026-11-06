<?php

namespace App\Filament\Resources\Payments;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Billing\Support\Money;
use App\Filament\Support\BillingActions;
use App\Models\Payment;
use App\Models\Refund;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;

/** Refunds are references to money returned elsewhere; nothing here moves money. */
final class PaymentActions
{
    private const WATCH = ['refunded_amount'];

    public static function refundable(Payment $payment): int
    {
        $held = (int) $payment->refunds()->whereIn('status', [RefundStatus::Pending, RefundStatus::Succeeded])->sum('amount');

        return max(0, $payment->amount - $held);
    }

    public static function recordRefund(): Action
    {
        return Action::make('recordRefund')->label('Record refund')->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalDescription(__('Record a refund that was already made outside this system. No money is moved.'))
            ->visible(fn (Payment $record) => BillingActions::canWrite()
                && $record->status === PaymentStatus::Succeeded && self::refundable($record) > 0)
            ->fillForm(fn (Payment $record) => ['amount' => BillingActions::majorAmount(self::refundable($record), $record->currency)])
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
                    'amount' => Money::toMinor($data['amount'], $record->currency),
                    'status' => $data['status'],
                    'reason' => $data['reason'] ?? null,
                ], fn ($value) => $value !== null && $value !== '')),
                'Refund recorded', $record, self::WATCH,
            ));
    }

    public static function settleRefund(): Action
    {
        return Action::make('settleRefund')->label('Update pending refund')->icon(Heroicon::OutlinedArrowPath)->color('gray')
            ->visible(fn (Payment $record) => BillingActions::canWrite() && $record->refunds()->where('status', RefundStatus::Pending)->exists())
            ->schema(fn (Payment $record) => [
                Select::make('refund')->required()
                    ->options(fn () => $record->refunds()->where('status', RefundStatus::Pending)->pluck('reference', 'id')->all()),
                Select::make('status')->required()
                    ->options(['succeeded' => __('Succeeded'), 'failed' => __('Failed'), 'canceled' => __('Canceled')]),
            ])
            ->action(fn (Payment $record, array $data) => BillingActions::run(
                'payment.refund_updated',
                fn () => app(RefundRecorder::class)->transition(
                    Refund::query()->where('payment_id', $record->id)->findOrFail($data['refund']),
                    RefundStatus::from($data['status']),
                ),
                'Refund updated', $record, self::WATCH,
            ));
    }
}
