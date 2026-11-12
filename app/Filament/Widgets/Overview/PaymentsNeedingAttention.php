<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

/** Payments waiting on the customer (3-D Secure, redirect) and gateway collections that must be refunded. */
class PaymentsNeedingAttention extends TableWidget
{
    protected function getTableHeading(): string|Htmlable|null
    {
        return __('Payments requiring action');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Payment::query()->with('customer')
                ->where(fn (Builder $q) => $q->where('status', PaymentStatus::RequiresAction)->orWhereNotNull('requires_refund_at'))
                ->latest())
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10])
            ->columns([
                TextColumn::make('customer.name')->label('Customer')->placeholder('-')
                    ->description(fn (Payment $record) => $record->customer?->email),
                TextColumn::make('reason')->label('Needs')->badge()->color('warning')
                    ->state(fn (Payment $record) => $record->requires_refund_at ? __('Refund required') : Locale::value($record->status->value, true)),
                TextColumn::make('amount')->formatStateUsing(fn ($state, Payment $record) => Money::format((int) $state, $record->currency)),
                TextColumn::make('created_at')->label('Created')->localDateTime(),
            ])
            ->recordUrl(fn (Payment $record) => PaymentResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('No payments need action'));
    }
}
