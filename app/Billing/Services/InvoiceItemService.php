<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Billing\Support\Patch;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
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
            ? Invoice::query()->find($data['invoice']) ?? throw BillingException::noSuch("No such invoice: ':id'", 'invoice', replace: ['id' => $data['invoice']])
            : null;

        if ($invoice) {
            $this->assertEditableInvoice($invoice);

            if ($invoice->customer_id !== $customer->id) {
                throw BillingException::invalid('The invoice does not belong to this customer.', 'invoice');
            }
        }

        $subscription = isset($data['subscription'])
            ? Subscription::query()->find($data['subscription']) ?? throw BillingException::noSuch("No such subscription: ':id'", 'subscription', replace: ['id' => $data['subscription']])
            : null;

        if ($subscription && $subscription->customer_id !== $customer->id) {
            throw BillingException::invalid('The subscription does not belong to this customer.', 'subscription');
        }

        $price = isset($data['price']) ? $this->price($data['price']) : null;

        $currency = strtolower($data['currency'] ?? $invoice?->currency ?? $customer->currency ?? $price?->currency ?? config('billing.default_currency', 'usd'));

        $price?->assertCurrency($currency, 'currency');
        [$quantity, $unit, $amount] = $this->amounts($data, $price, $currency);

        if ($invoice && $invoice->currency !== $currency) {
            throw new BillingException('The invoice is in :invoiceCurrency; an item in :currency cannot be added.', param: 'currency', errorCode: 'currency_mismatch', replace: ['invoiceCurrency' => $invoice->currency, 'currency' => $currency]);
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
                $this->attach($invoice, $item->refresh());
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
                    $item->currency,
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

    /**
     * Batch line editing on a draft invoice: removals, then updates, then additions, one recalculation, one `invoice.updated`.
     *
     * @param  list<array<string, mixed>>  $add  create() input, or `invoice_item` to attach a pending item
     * @param  array<string, array<string, mixed>>  $update  line id => updateLine() input
     * @param  array<string, string>  $remove  line id => delete | unassign (what happens to the invoice item behind the line)
     */
    public function editLines(Invoice $invoice, array $add = [], array $update = [], array $remove = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $add, $update, $remove): Invoice {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->assertEditableInvoice($invoice);
            $before = $invoice->toResource()->resolve();

            foreach ($remove as $id => $behavior) {
                $this->removeLine($invoice, (string) $id, $behavior);
            }

            foreach ($update as $id => $data) {
                $this->changeLine($invoice, (string) $id, $data);
            }

            foreach ($add as $data) {
                $this->addLine($invoice, $data);
            }

            $this->invoices->recalculate($invoice);

            $previous = Patch::previous($before, $invoice->refresh()->toResource()->resolve());

            if ($previous !== []) {
                $this->events->record('invoice.updated', $invoice, $previous);
            }

            return $invoice;
        });
    }

    /**
     * @param  array<string, mixed>  $data  description, metadata, period, quantity, amount, discountable, tax_rates, discounts
     */
    public function updateLine(Invoice $invoice, string $lineId, array $data): InvoiceLineItem
    {
        $invoice->lines()->find($lineId) ?? throw BillingException::missing("No such line item: ':id'", 'line_id', replace: ['id' => $lineId]);
        $this->editLines($invoice, update: [$lineId => $data]);

        return InvoiceLineItem::query()->with('invoice')->findOrFail($lineId);
    }

    private function line(Invoice $invoice, string $id): InvoiceLineItem
    {
        return $invoice->lines()->find($id) ?? throw BillingException::noSuch("No such line item: ':id'", 'line_id', replace: ['id' => $id]);
    }

    /** @param  array<string, mixed>  $data */
    private function addLine(Invoice $invoice, array $data): void
    {
        $customer = Customer::query()->findOrFail($invoice->customer_id);

        if (empty($data['invoice_item'])) {
            $this->create($customer, $data + ['invoice' => $invoice->id, 'currency' => $invoice->currency]);

            return;
        }

        $item = InvoiceItem::query()->whereNull('invoice_id')->find($data['invoice_item'])
            ?? throw BillingException::noSuch("No such pending invoice item: ':id'", 'invoice_item', replace: ['id' => $data['invoice_item']]);

        if ($item->customer_id !== $customer->id || $item->currency !== $invoice->currency) {
            throw BillingException::invalid("The invoice item does not match this invoice's customer and currency.", 'invoice_item');
        }

        $this->invoices->addLines($invoice, [$this->invoices->lineFromItem($item)]);
        $this->events->record('invoiceitem.updated', $item->refresh(), ['invoice' => null]);
    }

    private function removeLine(Invoice $invoice, string $id, string $behavior): void
    {
        $line = $this->line($invoice, $id);
        $item = $line->invoice_item_id ? InvoiceItem::query()->find($line->invoice_item_id) : null;

        $line->delete();

        if (! $item) {
            return;
        }

        if ($behavior === 'unassign') {
            $item->update(['invoice_id' => null]);
            $this->events->record('invoiceitem.updated', $item->refresh(), ['invoice' => $invoice->id]);

            return;
        }

        $this->events->record('invoiceitem.deleted', $item);
        $item->delete();
    }

    /** @param  array<string, mixed>  $data */
    private function changeLine(Invoice $invoice, string $id, array $data): void
    {
        $line = $this->line($invoice, $id);
        $item = $line->invoice_item_id ? InvoiceItem::query()->find($line->invoice_item_id) : null;

        if ($line->proration && array_intersect(['amount', 'quantity', 'discountable', 'discounts'], array_keys($data))) {
            throw new BillingException('Proration lines can only change their description, metadata, period and tax rates.', param: 'line_id', errorCode: 'invoice_line_not_editable');
        }

        $changes = array_intersect_key($data, array_flip(['discountable']));

        if (array_key_exists('description', $data)) {
            $changes['description'] = (string) $data['description'];
        }

        if (array_key_exists('metadata', $data)) {
            $changes['metadata'] = Patch::metadata($line->metadata, $data['metadata']);
        }

        if (array_key_exists('tax_rates', $data)) {
            $changes['tax_rate_ids'] = $this->invoices->resolveTaxRates($data['tax_rates'] ?? []) ?: null;
        }

        if (isset($data['period'])) {
            $changes['period_start'] = $data['period']['start'];
            $changes['period_end'] = $data['period']['end'];
        }

        if (isset($data['amount']) || isset($data['quantity'])) {
            $quantity = (int) ($data['quantity'] ?? $line->quantity);

            if (isset($data['amount'])) {
                $amount = (int) $data['amount'];
            } else {
                $price = $line->price_id && ! $line->subscription_item_id ? Price::query()->find($line->price_id) : null;
                $amount = $price ? $price->amountForQuantity($quantity, $invoice->currency) : Amount::mul((int) $line->unit_amount, $quantity);
            }

            $changes += ['quantity' => $quantity, 'amount' => $amount, 'unit_amount' => $quantity > 0 ? (int) round($amount / $quantity) : $amount];
        }

        if (array_key_exists('discounts', $data)) {
            $changes['discount_ids'] = $this->replaceLineDiscounts($invoice, $line, $item, $data['discounts'] ?? []);
        }

        $line->update($changes);

        if ($item) {
            $this->mirrorToItem($item, $line->refresh());
        }
    }

    /**
     * @param  list<array<string, string>>  $specs
     * @return list<string>|null
     */
    private function replaceLineDiscounts(Invoice $invoice, InvoiceLineItem $line, ?InvoiceItem $item, array $specs): ?array
    {
        if ($specs !== [] && ! $item) {
            throw new BillingException('Discounts can only be set on lines created from invoice items.', param: 'discounts', errorCode: 'invoice_line_not_editable');
        }

        $customer = Customer::query()->findOrFail($invoice->customer_id);
        $ids = [];

        foreach ($specs as $spec) {
            $ids[] = $this->discounts->redeem(
                $this->discounts->resolve($spec['coupon'] ?? null, $spec['promotion_code'] ?? null),
                $customer,
                null,
                ['invoice_item_id' => $item->id, 'currency' => $invoice->currency],
            )->id;
        }

        foreach ($line->discount_ids ?? [] as $old) {
            $discount = Discount::query()->find($old);

            if ($discount) {
                $this->discounts->end($discount);
            }
        }

        return $ids ?: null;
    }

    private function mirrorToItem(InvoiceItem $item, InvoiceLineItem $line): void
    {
        $before = $item->toResource()->resolve();

        $item->update($line->only([
            'description', 'quantity', 'unit_amount', 'amount', 'discountable', 'discount_ids', 'tax_rate_ids', 'period_start', 'period_end', 'metadata',
        ]));

        $previous = Patch::previous($before, $item->refresh()->toResource()->resolve());

        if ($previous !== []) {
            $this->events->record('invoiceitem.updated', $item, $previous);
        }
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
            throw new BillingException('Invoice :id is :status; its items can no longer be changed.', param: 'invoice', errorCode: 'invoice_not_editable', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
        }
    }

    private function price(string $id): Price
    {
        $price = Price::query()->with('product')->find($id) ?? throw BillingException::noSuch("No such price: ':id'", 'price', replace: ['id' => $id]);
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
    private function amounts(array $data, ?Price $price, string $currency): array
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
        $amount = $price ? $price->amountForQuantity($quantity, $currency) : Amount::mul((int) $data['unit_amount'], $quantity);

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
