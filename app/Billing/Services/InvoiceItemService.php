<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Patch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * One-off charges and credits. Pending until an invoice sweeps them up; editable only until then
 * (or while the invoice they are on is still a draft).
 */
class InvoiceItemService
{
    public function __construct(
        private readonly EventRecorder $events,
        private readonly InvoiceService $invoices,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * @param  array<string, mixed>  $data  amount | (price + quantity) | (unit_amount + quantity), currency, description,
     *                                      discountable, discounts, invoice, subscription, tax_rates, period, metadata
     */
    public function create(Customer $customer, array $data): InvoiceItem
    {
        $invoice = isset($data['invoice'])
            ? Invoice::query()->find($data['invoice']) ?? throw BillingException::missing("No such invoice: '{$data['invoice']}'", 'invoice')
            : null;

        if ($invoice) {
            $this->assertEditableInvoice($invoice);

            if ($invoice->customer_id !== $customer->id) {
                throw BillingException::invalid('The invoice does not belong to this customer.', 'invoice');
            }
        }

        $subscription = isset($data['subscription'])
            ? Subscription::query()->find($data['subscription']) ?? throw BillingException::missing("No such subscription: '{$data['subscription']}'", 'subscription')
            : null;

        if ($subscription && $subscription->customer_id !== $customer->id) {
            throw BillingException::invalid('The subscription does not belong to this customer.', 'subscription');
        }

        $price = isset($data['price']) ? $this->price($data['price']) : null;
        [$quantity, $unit, $amount] = $this->amounts($data, $price);

        $currency = strtolower($data['currency'] ?? $invoice?->currency ?? $price?->currency ?? $customer->currency ?? config('billing.default_currency', 'usd'));

        if ($price && $price->currency !== $currency) {
            throw BillingException::invalid("The price is in {$price->currency}, not {$currency}.", 'currency');
        }

        if ($invoice && $invoice->currency !== $currency) {
            throw new BillingException("The invoice is in {$invoice->currency}; an item in {$currency} cannot be added.", param: 'currency', errorCode: 'currency_mismatch');
        }

        $this->invoices->assertCurrency($customer, $currency);

        return DB::transaction(function () use ($customer, $data, $invoice, $subscription, $price, $quantity, $unit, $amount, $currency): InvoiceItem {
            $item = InvoiceItem::create([
                'customer_id' => $customer->id,
                'subscription_id' => $subscription?->id,
                'price_id' => $price?->id,
                'description' => $data['description'] ?? $price?->product?->name ?? '',
                'quantity' => $quantity,
                'unit_amount' => $unit,
                'amount' => $amount,
                'currency' => $currency,
                'discountable' => (bool) ($data['discountable'] ?? $amount > 0),
                'tax_rate_ids' => isset($data['tax_rates']) ? $this->invoices->resolveTaxRates($data['tax_rates']) : null,
                'period_start' => $data['period']['start'] ?? null,
                'period_end' => $data['period']['end'] ?? null,
                'metadata' => $data['metadata'] ?? null,
            ]);

            if (! empty($data['discounts'])) {
                $item->update(['discount_ids' => $this->redeemDiscounts($item, $customer, $data['discounts'])]);
            }

            if ($invoice) {
                $this->attach($invoice, $item);
            }

            $item->refresh();
            $this->events->record('invoiceitem.created', $item);

            return $item;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(InvoiceItem $item, array $data): InvoiceItem
    {
        return DB::transaction(function () use ($item, $data): InvoiceItem {
            $item = InvoiceItem::query()->lockForUpdate()->findOrFail($item->id);
            $invoice = $this->assertEditable($item);

            if ($item->proration) {
                throw new BillingException('Proration items cannot be edited.', errorCode: 'invoice_item_not_editable');
            }

            $before = $item->toResource()->resolve();
            $changes = array_intersect_key($data, array_flip(['description', 'discountable']));

            if (array_key_exists('metadata', $data)) {
                $changes['metadata'] = Patch::metadata($item->metadata, $data['metadata']);
            }

            if (isset($data['tax_rates'])) {
                $changes['tax_rate_ids'] = $this->invoices->resolveTaxRates($data['tax_rates']) ?: null;
            }

            if (isset($data['period'])) {
                $changes['period_start'] = $data['period']['start'] ?? null;
                $changes['period_end'] = $data['period']['end'] ?? null;
            }

            if (isset($data['amount']) || isset($data['unit_amount']) || isset($data['quantity'])) {
                if ($item->price_id && (isset($data['amount']) || isset($data['unit_amount']))) {
                    throw BillingException::invalid('The amount of a price-based item cannot be changed; change its quantity instead.', 'amount');
                }

                $input = match (true) {
                    $item->price_id !== null => ['quantity' => $data['quantity'] ?? $item->quantity],
                    isset($data['amount']) => ['amount' => $data['amount'], 'quantity' => $data['quantity'] ?? null],
                    default => ['unit_amount' => $data['unit_amount'] ?? $item->unit_amount, 'quantity' => $data['quantity'] ?? $item->quantity],
                };

                [$quantity, $unit, $amount] = $this->amounts(
                    array_filter($input, fn ($v) => $v !== null),
                    $item->price_id ? Price::query()->findOrFail($item->price_id) : null,
                );
                $changes += ['quantity' => $quantity, 'unit_amount' => $unit, 'amount' => $amount];
            }

            $item->update($changes);

            if ($invoice) {
                $this->syncLine($invoice, $item);
            }

            $previous = Patch::previous($before, $item->refresh()->toResource()->resolve());

            if ($previous !== []) {
                $this->events->record('invoiceitem.updated', $item, $previous);
            }

            return $item;
        });
    }

    public function delete(InvoiceItem $item): InvoiceItem
    {
        return DB::transaction(function () use ($item): InvoiceItem {
            $item = InvoiceItem::query()->lockForUpdate()->findOrFail($item->id);
            $invoice = $this->assertEditable($item);

            if ($invoice) {
                $invoice->lines()->where('invoice_item_id', $item->id)->delete();
                $this->invoices->recalculate($invoice);
            }

            $this->events->record('invoiceitem.deleted', $item);
            $item->delete();

            return $item;
        });
    }

    private function attach(Invoice $invoice, InvoiceItem $item): void
    {
        $this->invoices->addLines($invoice, [$this->invoices->lineFromItem($item)]);
        $this->invoices->recalculate($invoice);
    }

    private function syncLine(Invoice $invoice, InvoiceItem $item): void
    {
        $line = $this->invoices->lineFromItem($item);
        unset($line['invoice_item_id']);

        $invoice->lines()->where('invoice_item_id', $item->id)->get()->each(fn ($l) => $l->update($line));
        $this->invoices->recalculate($invoice);
    }

    /** @return Invoice|null the draft invoice the item sits on, null while pending */
    private function assertEditable(InvoiceItem $item): ?Invoice
    {
        if ($item->invoice_id === null) {
            return null;
        }

        $invoice = Invoice::query()->findOrFail($item->invoice_id);
        $this->assertEditableInvoice($invoice);

        return $invoice;
    }

    private function assertEditableInvoice(Invoice $invoice): void
    {
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw new BillingException("Invoice {$invoice->id} is {$invoice->status->value}; its items can no longer be changed.", param: 'invoice', errorCode: 'invoice_not_editable');
        }
    }

    private function price(string $id): Price
    {
        $price = Price::query()->with('product')->find($id) ?? throw BillingException::missing("No such price: '{$id}'", 'price');
        $price->assertUsable();

        if ($price->type !== 'one_time') {
            throw BillingException::invalid('Only one-time prices can be used on invoice items.', 'price');
        }

        return $price;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{int, int, int} quantity, unit amount, amount
     */
    private function amounts(array $data, ?Price $price): array
    {
        $given = array_filter([isset($data['amount']), $price !== null, isset($data['unit_amount'])]);

        if (count($given) !== 1) {
            throw BillingException::invalid('Specify exactly one of amount, price and unit_amount.', 'amount');
        }

        if (isset($data['amount'])) {
            if (isset($data['quantity'])) {
                throw BillingException::invalid('quantity can only be used with price or unit_amount.', 'quantity');
            }

            return [1, (int) $data['amount'], (int) $data['amount']];
        }

        $quantity = (int) ($data['quantity'] ?? 1);
        $amount = $price ? $price->amountForQuantity($quantity) : (int) $data['unit_amount'] * $quantity;

        return [$quantity, $quantity > 0 ? (int) round($amount / $quantity) : $amount, $amount];
    }

    /**
     * @param  list<array{coupon?: string, promotion_code?: string}>  $specs
     * @return list<string>
     */
    private function redeemDiscounts(InvoiceItem $item, Customer $customer, array $specs): array
    {
        return array_map(fn (array $spec) => $this->discounts->redeem(
            $this->discounts->resolve($spec['coupon'] ?? null, $spec['promotion_code'] ?? null),
            $customer,
            null,
            ['invoice_item_id' => $item->id, 'currency' => $item->currency],
        )->id, $specs);
    }
}
