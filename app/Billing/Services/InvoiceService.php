<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\CouponDuration;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Period;
use App\Billing\Support\Sequences;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    public function __construct(
        private readonly EventRecorder $events,
        private readonly SubscriptionLifecycle $lifecycle,
    ) {}

    /**
     * Build a draft invoice for a subscription.
     *
     * Licensed items are billed in advance for $advance; metered items in arrears for $arrears.
     * Pending invoice items (prorations) for the subscription are always swept in.
     */
    public function draftForSubscription(
        Subscription $subscription,
        BillingReason $reason,
        ?Period $advance = null,
        ?Period $arrears = null,
        bool $trial = false,
    ): Invoice {
        $subscription->loadMissing('items.price.product');
        $period = $advance ?? $arrears;

        $invoice = Invoice::create([
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'status' => InvoiceStatus::Draft,
            'billing_reason' => $reason,
            'collection_method' => $subscription->collection_method,
            'currency' => $subscription->currency,
            'period_start' => $period?->start,
            'period_end' => $period?->end,
        ]);

        foreach ($subscription->items as $item) {
            $price = $item->price;
            $name = $price->product->name;

            if ($advance && ! $price->isMetered()) {
                $unit = $trial ? 0 : $price->unit_amount;

                $invoice->lines()->create([
                    'subscription_item_id' => $item->id,
                    'price_id' => $price->id,
                    'description' => $trial ? "Trial period for {$name}" : "{$item->quantity} × {$name}",
                    'quantity' => $item->quantity,
                    'unit_amount' => $unit,
                    'amount' => $unit * $item->quantity,
                    'period_start' => $advance->start,
                    'period_end' => $advance->end,
                ]);
            }

            if ($arrears && $price->isMetered()) {
                $usage = $item->usageBetween($arrears->start, $arrears->end);

                if ($usage > 0) {
                    $invoice->lines()->create([
                        'subscription_item_id' => $item->id,
                        'price_id' => $price->id,
                        'description' => "{$usage} × {$name} (usage)",
                        'quantity' => $usage,
                        'unit_amount' => $price->unit_amount,
                        'amount' => $usage * $price->unit_amount,
                        'period_start' => $arrears->start,
                        'period_end' => $arrears->end,
                    ]);
                }
            }
        }

        $this->sweepPendingItems($invoice, $subscription);
        $this->recalculate($invoice);

        return $invoice;
    }

    public function hasPendingItems(Subscription $subscription): bool
    {
        return InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->exists();
    }

    public function recalculate(Invoice $invoice): void
    {
        $subtotal = (int) $invoice->lines()->sum('amount');
        $discount = $this->applicableDiscount($invoice);
        $discountAmount = $discount?->coupon->discountFor($subtotal, $invoice->currency) ?? 0;

        $invoice->update([
            'subtotal' => $subtotal,
            'discount_id' => $discountAmount > 0 ? $discount->id : null,
            'total_discount_amount' => $discountAmount,
            'total' => $subtotal - $discountAmount,
        ]);
    }

    /**
     * Lock the invoice: number it, apply customer credit balance and open it for payment.
     * A zero amount due is marked paid straight away.
     */
    public function finalize(Invoice $invoice): Invoice
    {
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw BillingException::state('Only draft invoices can be finalized.');
        }

        DB::transaction(function () use ($invoice): void {
            $customer = Customer::withTrashed()->lockForUpdate()->findOrFail($invoice->customer_id);
            $starting = in_array($customer->currency, [null, $invoice->currency], true) ? $customer->balance : 0;

            if ($invoice->total >= 0) {
                $creditUsed = min($invoice->total, max(0, -$starting));
                $amountDue = $invoice->total - $creditUsed;
                $ending = $starting + $creditUsed;
            } else {
                // Net credit (e.g. a downgrade proration) goes to the customer's balance.
                $amountDue = 0;
                $ending = $starting + $invoice->total;
            }

            if ($ending !== $starting) {
                app(CustomerBalanceService::class)->apply($customer, $ending - $starting, 'applied_to_invoice', $invoice->currency, ['invoice_id' => $invoice->id]);
            }

            $invoice->update([
                'number' => $this->nextNumber(),
                'status' => InvoiceStatus::Open,
                'starting_balance' => $starting,
                'ending_balance' => $ending,
                'amount_due' => $amountDue,
                'amount_remaining' => $amountDue,
                'due_date' => $invoice->collection_method === CollectionMethod::SendInvoice
                    ? now()->addDays($invoice->subscription?->days_until_due ?? config('billing.default_days_until_due'))
                    : null,
                'finalized_at' => now(),
            ]);

            $this->consumeOnceDiscount($invoice);
            $this->events->record('invoice.finalized', $invoice);

            if ($amountDue === 0) {
                $this->markPaid($invoice);
            }
        });

        return $invoice->refresh();
    }

    public function markPaid(Invoice $invoice, ?Payment $payment = null, bool $outOfBand = false): Invoice
    {
        if (! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
            throw BillingException::state("Invoice {$invoice->id} is {$invoice->status->value} and cannot be paid.");
        }

        DB::transaction(function () use ($invoice, $outOfBand): void {
            $invoice->update([
                'status' => InvoiceStatus::Paid,
                'amount_paid' => $invoice->amount_due,
                'amount_remaining' => 0,
                'paid_at' => now(),
                'next_payment_attempt' => null,
                'paid_out_of_band' => $outOfBand,
            ]);

            $this->events->record('invoice.paid', $invoice);

            if ($invoice->subscription) {
                $this->lifecycle->recover($invoice->subscription);
            }
        });

        return $invoice;
    }

    public function void(Invoice $invoice): Invoice
    {
        if (! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
            throw BillingException::state('Only open or uncollectible invoices can be voided.');
        }

        DB::transaction(function () use ($invoice): void {
            // Undo whatever this invoice did to the customer's balance.
            $customer = Customer::withTrashed()->lockForUpdate()->findOrFail($invoice->customer_id);
            $applied = $invoice->ending_balance - $invoice->starting_balance;

            if ($applied !== 0) {
                app(CustomerBalanceService::class)->apply($customer, -$applied, 'unapplied_from_invoice', $invoice->currency, ['invoice_id' => $invoice->id]);
            }

            $invoice->update([
                'status' => InvoiceStatus::Void,
                'amount_remaining' => 0,
                'next_payment_attempt' => null,
                'voided_at' => now(),
            ]);

            $this->events->record('invoice.voided', $invoice);

            if ($invoice->subscription) {
                $this->lifecycle->recover($invoice->subscription);
            }
        });

        return $invoice;
    }

    public function markUncollectible(Invoice $invoice): Invoice
    {
        if ($invoice->status !== InvoiceStatus::Open) {
            throw BillingException::state('Only open invoices can be marked uncollectible.');
        }

        $invoice->update([
            'status' => InvoiceStatus::Uncollectible,
            'next_payment_attempt' => null,
            'marked_uncollectible_at' => now(),
        ]);

        $this->events->record('invoice.marked_uncollectible', $invoice);

        return $invoice;
    }

    private function sweepPendingItems(Invoice $invoice, Subscription $subscription): void
    {
        $pending = InvoiceItem::query()
            ->where('subscription_id', $subscription->id)
            ->whereNull('invoice_id')
            ->orderBy('created_at')
            ->get();

        foreach ($pending as $item) {
            $invoice->lines()->create([
                'price_id' => $item->price_id,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_amount' => $item->unit_amount,
                'amount' => $item->amount,
                'proration' => $item->proration,
                'period_start' => $item->period_start,
                'period_end' => $item->period_end,
                'metadata' => ['invoice_item' => $item->id],
            ]);

            $item->update(['invoice_id' => $invoice->id]);
        }
    }

    /**
     * A subscription-level discount wins over a customer-level one.
     */
    private function applicableDiscount(Invoice $invoice): ?Discount
    {
        return Discount::query()
            ->with('coupon')
            ->activeAt(now())
            ->where('customer_id', $invoice->customer_id)
            ->where(fn ($q) => $q->where('subscription_id', $invoice->subscription_id)->orWhereNull('subscription_id'))
            ->orderByRaw('subscription_id is null')
            ->first();
    }

    private function consumeOnceDiscount(Invoice $invoice): void
    {
        if (! $invoice->discount_id) {
            return;
        }

        $discount = Discount::query()->with('coupon')->find($invoice->discount_id);

        if ($discount?->coupon->duration === CouponDuration::Once && $discount->end === null) {
            $discount->update(['end' => now()]);
        }
    }

    private function nextNumber(): string
    {
        return sprintf('%s-%06d', config('billing.invoice_number_prefix'), Sequences::next('invoice'));
    }
}
