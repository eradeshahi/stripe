<?php

namespace App\Http\Resources;

use App\Models\CreditBalanceTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CreditBalanceTransaction */
class CreditBalanceTransactionResource extends JsonResource
{
    /** @return array{type: string, monetary: array{currency: string, value: int}} */
    public static function monetary(int $value, string $currency): array
    {
        return ['type' => 'monetary', 'monetary' => ['currency' => $currency, 'value' => $value]];
    }

    public function toArray(Request $request): array
    {
        $credit = $this->type === 'credit';
        $amount = self::monetary($this->amount, $this->currency);
        $application = ['invoice' => $this->invoice_id, 'invoice_line_item' => $this->invoice_line_item_id];

        return [
            'id' => $this->id,
            'object' => 'billing.credit_balance_transaction',
            'livemode' => (bool) $this->livemode,
            'type' => $this->type,
            'credit' => $credit ? array_filter([
                'amount' => $amount,
                'type' => 'credits_'.$this->kind,
                'credits_application_invoice_voided' => $this->kind === 'application_invoice_voided' ? $application : null,
                'credits_application_credit_note' => $this->kind === 'application_credit_note' ? $application + ['credit_note' => $this->credit_note_id] : null,
            ]) : null,
            'debit' => $credit ? null : array_filter([
                'amount' => $amount,
                'type' => 'credits_'.$this->kind,
                'credits_applied' => $this->kind === 'applied' ? $application : null,
                'credits_credit_note_voided' => $this->kind === 'credit_note_voided' ? $application + ['credit_note' => $this->credit_note_id] : null,
            ]),
            'credit_grant' => $this->credit_grant_id,
            'customer' => $this->customer_id,
            'effective_at' => $this->effective_at->getTimestamp(),
            'test_clock' => $this->customer?->test_clock_id,
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
