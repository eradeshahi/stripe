<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Models\Customer;
use App\Models\CustomerBalanceTransaction;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of customer.balance. Every change is a ledger row; negative amounts are credit.
 */
class CustomerBalanceService
{
    public const ADJUSTMENT = 'adjustment';

    public const TYPES = [
        'adjustment', 'initial', 'applied_to_invoice', 'unapplied_from_invoice',
        'credit_note', 'invoice_overpaid', 'invoice_too_large',
    ];

    public function __construct(private readonly EventRecorder $events) {}

    /**
     * @param  array{description?: ?string, metadata?: ?array<string, string>, invoice_id?: ?string, credit_note_id?: ?string, silent?: bool}  $attributes
     */
    public function apply(Customer $customer, int $amount, string $type, ?string $currency = null, array $attributes = []): CustomerBalanceTransaction
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown balance transaction type [{$type}].");
        }

        if ($amount === 0) {
            throw BillingException::invalid('The amount must not be zero.', 'amount');
        }

        $transaction = DB::transaction(function () use ($customer, $amount, $type, $currency, $attributes): CustomerBalanceTransaction {
            $locked = Customer::withTrashed()->lockForUpdate()->findOrFail($customer->getKey());

            if ($locked->trashed() && $type === self::ADJUSTMENT) {
                throw BillingException::missing("No such customer: ':id'", 'customer', replace: ['id' => $locked->id]);
            }

            $currency = strtolower($currency ?? $locked->currency ?? '');

            if ($currency === '') {
                throw BillingException::invalid('A currency is required.', 'currency');
            }

            if ($locked->currency !== null && $locked->currency !== $currency) {
                throw new BillingException(
                    "The customer's balance is in :balanceCurrency; :currency cannot be applied to it.",
                    param: 'currency',
                    errorCode: 'currency_mismatch',
                    replace: ['balanceCurrency' => $locked->currency, 'currency' => $currency],
                );
            }

            $previous = $locked->balance;
            $ending = Amount::add($previous, $amount);
            $locked->update(['balance' => $ending, 'currency' => $currency]);

            $transaction = CustomerBalanceTransaction::create([
                'customer_id' => $locked->id,
                'type' => $type,
                'amount' => $amount,
                'ending_balance' => $ending,
                'currency' => $currency,
                'description' => $attributes['description'] ?? null,
                'invoice_id' => $attributes['invoice_id'] ?? null,
                'credit_note_id' => $attributes['credit_note_id'] ?? null,
                'metadata' => $attributes['metadata'] ?? null,
            ]);

            if (! ($attributes['silent'] ?? false)) {
                $this->events->record('customer.updated', $locked, ['balance' => $previous]);
            }

            return $transaction;
        });

        $customer->refresh();

        return $transaction;
    }
}
