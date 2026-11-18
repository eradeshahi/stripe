<?php

namespace App\Http\Resources;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\Expand;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('lines');
        // Until finalized, a draft shows the customer's current contact details.
        $customer = $this->relationLoaded('customer') || $this->status === InvoiceStatus::Draft ? $this->customer : null;

        foreach ($this->lines as $line) {
            $line->setRelation('invoice', $this->resource);
        }

        $final = $this->hosted_token !== null;

        return [
            'id' => $this->id,
            'object' => 'invoice',
            'livemode' => (bool) $this->livemode,
            'number' => $this->number,
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->relationLoaded('customer') ? $this->customer : null, CustomerResource::class),
            'subscription' => $this->subscription_id,
            'parent' => $this->subscription_id ? [
                'type' => 'subscription_details',
                'subscription_details' => ['subscription' => $this->subscription_id],
            ] : null,
            'status' => $this->status->value,
            'billing_reason' => $this->billing_reason->value,
            'collection_method' => $this->collection_method->value,
            'currency' => $this->currency,
            'auto_advance' => (bool) $this->auto_advance,
            'automatically_finalizes_at' => $this->automatically_finalizes_at?->getTimestamp(),
            'attempted' => (bool) $this->attempted,
            'attempt_count' => $this->attempt_count,
            'next_payment_attempt' => $this->next_payment_attempt?->getTimestamp(),
            'due_date' => $this->due_date?->getTimestamp(),
            'effective_at' => $this->effective_at?->getTimestamp(),
            'calculation_version' => $this->calculation_version,
            'customer_email' => $this->customer_email ?? $customer?->email,
            'customer_name' => $this->customer_name ?? $customer?->name,
            'customer_phone' => $this->customer_phone,
            'customer_address' => $this->customer_address,
            'customer_tax_exempt' => $this->customer_tax_exempt,
            'description' => $this->description,
            'footer' => $this->footer,
            'statement_descriptor' => $this->statement_descriptor,
            'custom_fields' => $this->custom_fields,
            'default_tax_rates' => $this->default_tax_rates ?? [],
            'automatic_tax' => [
                'enabled' => (bool) $this->automatic_tax_enabled,
                'status' => $this->automatic_tax_enabled ? $this->automatic_tax_status : null,
                'liability' => null,
                'disabled_reason' => null,
            ],
            'last_finalization_error' => $this->last_finalization_error,
            'discounts' => $this->discount_ids ?? collect($this->total_discount_amounts ?? [])->pluck('discount')->all(),
            'lines' => [
                'object' => 'list',
                'data' => InvoiceLineItemResource::collection($this->lines)->resolve($request),
                'has_more' => false,
                'url' => $this->exists ? "/v1/invoices/{$this->id}/lines" : '/v1/invoices/upcoming/lines',
            ],
            'period_start' => $this->period_start?->getTimestamp(),
            'period_end' => $this->period_end?->getTimestamp(),
            'subtotal' => $this->subtotal,
            'subtotal_excluding_tax' => $this->subtotal_excluding_tax,
            'total_discount_amount' => $this->total_discount_amount,
            'total_discount_amounts' => $this->total_discount_amounts ?? [],
            'total_taxes' => array_map(fn (array $tax) => [
                'amount' => $tax['amount'],
                'tax_behavior' => $tax['inclusive'] ? 'inclusive' : 'exclusive',
                'taxable_amount' => $tax['taxable_amount'] ?? null,
                'tax_rate_details' => ['tax_rate' => $tax['tax_rate']],
            ], $this->total_taxes ?? []),
            'total_pretax_credit_amounts' => $this->total_pretax_credit_amounts ?? [],
            'total' => $this->total,
            'total_excluding_tax' => $this->total_excluding_tax,
            'amount_due' => $this->amount_due,
            'amount_paid' => $this->amount_paid,
            'amount_remaining' => $this->amount_remaining,
            'amount_overpaid' => $this->amount_overpaid,
            'amount_paid_out_of_band' => $this->amount_paid_out_of_band,
            'starting_balance' => $this->starting_balance,
            'ending_balance' => $this->ending_balance,
            'pre_payment_credit_notes_amount' => $this->pre_payment_credit_notes_amount,
            'post_payment_credit_notes_amount' => $this->post_payment_credit_notes_amount,
            'paid_out_of_band' => (bool) $this->paid_out_of_band,
            'last_payment_reference' => $this->last_payment_reference,
            'last_payment_error' => $this->last_payment_error,
            'payments' => $this->when(
                $this->exists && Expand::has($request, 'payments'),
                fn () => [
                    'object' => 'list',
                    'data' => InvoicePaymentResource::collection($this->invoicePayments)->resolve($request),
                    'has_more' => false,
                    'url' => "/v1/invoices/{$this->id}/payments",
                ],
            ),
            'status_transitions' => [
                'finalized_at' => $this->finalized_at?->getTimestamp(),
                'paid_at' => $this->paid_at?->getTimestamp(),
                'voided_at' => $this->voided_at?->getTimestamp(),
                'marked_uncollectible_at' => $this->marked_uncollectible_at?->getTimestamp(),
            ],
            'hosted_invoice_url' => $final ? $this->hostedUrl() : null,
            'invoice_pdf' => $final ? $this->pdfUrl() : null,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
