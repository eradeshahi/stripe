<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Billing\Support\Patch;
use App\Billing\Support\PriceCalculator;
use App\Billing\Support\TaxCalculator;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\TaxRate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Credit notes adjust a finalized invoice. Before payment they reduce what is still due; after payment the
 * money side is recorded (customer balance credit, or references to refunds / out-of-band returns the merchant made).
 */
class CreditNoteService
{
    private const REASONS = ['duplicate', 'fraudulent', 'order_change', 'product_unsatisfactory'];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly InvoiceService $invoices,
        private readonly CustomerBalanceService $balances,
    ) {}

    /**
     * Same validation and arithmetic as create(), nothing persisted.
     *
     * @param  array<string, mixed>  $data
     */
    public function preview(Invoice $invoice, array $data): CreditNote
    {
        ['note' => $note, 'lines' => $lines] = $this->build($invoice, $data);

        return $note->setRelation('lines', collect($lines));
    }

    /**
     * @param  array<string, mixed>  $data  amount | lines[], reason, memo, metadata, effective_at,
     *                                      credit_amount, refund_amount, refund_reference, refunds[], out_of_band_amount
     */
    public function create(Invoice $invoice, array $data): CreditNote
    {
        return DB::transaction(function () use ($invoice, $data): CreditNote {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            ['note' => $note, 'lines' => $lines] = $this->build($invoice, $data, lock: true);

            $note->number = sprintf('%s-CN-%02d', $invoice->number, CreditNote::query()->where('invoice_id', $invoice->id)->count() + 1);
            $note->hosted_token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $note->save();

            foreach ($lines as $line) {
                $note->lines()->save($line);
            }

            $note->pretax_credit_amounts === null || app(CreditGrantService::class)->restoreForCreditNote($note, $lines);

            $pre = $note->pre_payment_amount;
            $before = ['amount_due' => $invoice->amount_due, 'amount_remaining' => $invoice->amount_remaining];

            $invoice->update([
                'amount_due' => $invoice->amount_due - $pre,
                'amount_remaining' => $invoice->amount_remaining - $pre,
                'pre_payment_credit_notes_amount' => $invoice->pre_payment_credit_notes_amount + $pre,
                'post_payment_credit_notes_amount' => $invoice->post_payment_credit_notes_amount + $note->post_payment_amount,
            ]);

            if ($note->credit_amount > 0) {
                $transaction = $this->balances->apply($invoice->customer, -$note->credit_amount, 'credit_note', $invoice->currency, [
                    'credit_note_id' => $note->id,
                    'invoice_id' => $invoice->id,
                    'description' => "Credit note {$note->number}",
                ]);
                $note->update(['customer_balance_transaction_id' => $transaction->id]);
            }

            $this->events->record('credit_note.created', $note->refresh());

            if ($pre > 0 && $invoice->amount_remaining === 0 && in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
                $this->invoices->settleCredited($invoice);
            } elseif ($pre > 0) {
                $this->events->record('invoice.updated', $invoice, $before);
            }

            return $note;
        });
    }

    public function void(CreditNote $note): CreditNote
    {
        return DB::transaction(function () use ($note): CreditNote {
            $note = CreditNote::query()->lockForUpdate()->findOrFail($note->id);

            if ($note->status === 'void') {
                return $note;
            }

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($note->invoice_id);

            if ($invoice->status !== InvoiceStatus::Open || $note->post_payment_amount > 0) {
                throw new BillingException('Only credit notes that reduced the amount due of a still open invoice can be voided.', errorCode: 'credit_note_not_voidable');
            }

            $pre = $note->pre_payment_amount;
            $before = ['amount_due' => $invoice->amount_due, 'amount_remaining' => $invoice->amount_remaining];

            $note->update(['status' => 'void', 'voided_at' => now()]);
            $note->pretax_credit_amounts === null || app(CreditGrantService::class)->reapplyForCreditNote($note);
            $invoice->update([
                'amount_due' => $invoice->amount_due + $pre,
                'amount_remaining' => $invoice->amount_remaining + $pre,
                'pre_payment_credit_notes_amount' => $invoice->pre_payment_credit_notes_amount - $pre,
            ]);

            $this->events->record('credit_note.voided', $note);
            $this->events->record('invoice.updated', $invoice, $before);

            return $note;
        });
    }

    /**
     * A refund that issued credit notes name (refunds[], by re_ id or reference) was reversed, or a pending one failed
     * or was canceled: the money is with the merchant and the customer is still owed it, so each such share stays on
     * the note as `reversed` and becomes customer balance credit (credit_amount). The note's total and the invoice are
     * unchanged; revenue counts it as balance credit. Runs inside the status change's transaction.
     */
    public function refundReversed(Refund $refund): void
    {
        $notes = CreditNote::query()->where('invoice_id', $refund->invoice_id)->where('status', 'issued')
            ->whereNotNull('refunds')->orderBy('id')->lockForUpdate()->get();

        foreach ($notes as $note) {
            $moved = 0;
            $entries = array_map(function (array $entry) use ($refund, &$moved): array {
                if (($entry['status'] ?? 'recorded') === 'recorded' && in_array($entry['reference'] ?? null, [$refund->id, $refund->reference], true)) {
                    $moved += (int) $entry['amount'];
                    $entry['status'] = 'reversed';
                }

                return $entry;
            }, $note->refunds);

            if ($moved === 0) {
                continue;
            }

            $previous = ['credit_amount' => $note->credit_amount, 'refunds' => $note->refunds];
            $transaction = $this->balances->apply(Customer::withTrashed()->findOrFail($note->customer_id), -$moved, 'credit_note', $note->currency, [
                'credit_note_id' => $note->id,
                'invoice_id' => $note->invoice_id,
                'description' => "Credit note {$note->number}: refund {$refund->reference} reversed",
            ]);

            if ($note->customer_balance_transaction_id === null) {
                $previous['customer_balance_transaction'] = null;
            }

            $note->update([
                'refunds' => $entries,
                'credit_amount' => $note->credit_amount + $moved,
                'customer_balance_transaction_id' => $note->customer_balance_transaction_id ?? $transaction->id,
            ]);

            $this->events->record('credit_note.updated', $note, $previous);
        }
    }

    /**
     * @param  array{memo?: ?string, metadata?: ?array}  $data
     */
    public function update(CreditNote $note, array $data): CreditNote
    {
        return DB::transaction(function () use ($note, $data): CreditNote {
            $note = CreditNote::query()->lockForUpdate()->findOrFail($note->id);
            $before = $note->toResource()->resolve();

            $changes = array_key_exists('memo', $data) ? ['memo' => $data['memo']] : [];

            if (array_key_exists('metadata', $data)) {
                $changes['metadata'] = Patch::metadata($note->metadata, $data['metadata']);
            }

            $note->update($changes);
            $previous = Patch::previous($before, $note->refresh()->toResource()->resolve());

            if ($previous !== []) {
                $this->events->record('credit_note.updated', $note, $previous);
            }

            return $note;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{note: CreditNote, lines: list<CreditNoteLine>}
     */
    private function build(Invoice $invoice, array $data, bool $lock = false): array
    {
        if (! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Paid, InvoiceStatus::Uncollectible], true)) {
            throw new BillingException('Invoice :id is :status; credit notes need an open, paid or uncollectible invoice.', param: 'invoice', errorCode: 'invoice_not_creditable', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
        }

        if (isset($data['reason']) && ! in_array($data['reason'], self::REASONS, true)) {
            throw BillingException::invalid('Invalid reason.', 'reason');
        }

        if (isset($data['amount']) === isset($data['lines'])) {
            throw BillingException::invalid('Specify exactly one of amount and lines.', 'amount');
        }

        if ($invoice->status !== InvoiceStatus::Paid && Payment::query()->where('invoice_id', $invoice->id)->where('status', PaymentStatus::Pending)->exists()) {
            throw new BillingException('A payment for this invoice is being processed; try again once it settles.', param: 'invoice', errorCode: 'invoice_payment_in_flight');
        }

        $lines = isset($data['amount']) ? [$this->flatLine($invoice, (int) $data['amount'])] : $this->lines($invoice, $data['lines']);

        $subtotal = array_sum(array_map(fn (CreditNoteLine $l) => $l->amount, $lines));
        $discount = array_sum(array_map(fn (CreditNoteLine $l) => $l->discount_amount, $lines));
        $tax = array_sum(array_map(fn (CreditNoteLine $l) => $l->tax_amount, $lines));
        $credits = $this->aggregateCredits($lines);
        $total = $subtotal - $discount - array_sum(array_column($credits, 'amount')) + $tax;

        if ($total < 1) {
            throw BillingException::invalid('A credit note must credit a positive amount.', isset($data['amount']) ? 'amount' : 'lines');
        }

        $issued = (int) CreditNote::query()->where('invoice_id', $invoice->id)->where('status', 'issued')->sum('total');

        if ($total > $invoice->total - $issued) {
            throw new BillingException('The credit note exceeds what is left to credit on the invoice (:left).', param: 'amount', errorCode: 'credit_note_amount_exceeds_invoice', replace: ['left' => $invoice->total - $issued]);
        }

        $pre = min($total, $invoice->amount_remaining);
        $post = $total - $pre;
        $credit = (int) ($data['credit_amount'] ?? 0);
        $outOfBand = (int) ($data['out_of_band_amount'] ?? 0);
        $refunds = $this->refunds($invoice, $data, $lock);

        if ($credit + $outOfBand + array_sum(array_column($refunds, 'amount')) !== $post) {
            throw new BillingException('The credit_amount, refund_amount and out_of_band_amount must add up to the post-payment amount (:post).', param: 'credit_amount', errorCode: 'credit_note_allocation_mismatch', replace: ['post' => $post]);
        }

        $refunded = CreditNote::query()->where('invoice_id', $invoice->id)->where('status', 'issued')->pluck('refunds')->filter()
            ->flatten(1)->reject(fn ($refund) => ($refund['status'] ?? null) === 'reversed')->sum(fn ($refund) => (int) ($refund['amount'] ?? 0));
        $refundable = $invoice->amount_paid - $refunded;

        if ($refunds && array_sum(array_column($refunds, 'amount')) > $refundable) {
            throw new BillingException('Refunds cannot exceed what the customer paid on this invoice (:refundable left to refund); use credit_amount or out_of_band_amount for the rest.', param: 'refund_amount', errorCode: 'credit_note_refund_exceeds_paid', replace: ['refundable' => $refundable]);
        }

        $note = new CreditNote([
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'status' => 'issued',
            'type' => $post === 0 ? 'pre_payment' : ($pre === 0 ? 'post_payment' : 'mixed'),
            'reason' => $data['reason'] ?? null,
            'memo' => $data['memo'] ?? null,
            'currency' => $invoice->currency,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'pretax_credit_amounts' => $credits ?: null,
            'total_taxes' => $this->aggregateTaxes($lines) ?: null,
            'tax' => $tax,
            'total' => $total,
            'pre_payment_amount' => $pre,
            'post_payment_amount' => $post,
            'credit_amount' => $credit,
            'out_of_band_amount' => $outOfBand ?: null,
            'refunds' => $refunds ?: null,
            'effective_at' => $data['effective_at'] ?? now(),
            'metadata' => $data['metadata'] ?? null,
            'email_type' => $data['email_type'] ?? 'credit_note',
        ]);

        return ['note' => $note, 'lines' => $lines];
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<CreditNoteLine>
     */
    private function lines(Invoice $invoice, array $specs): array
    {
        $invoiceLines = $invoice->lines()->get()->keyBy('id');
        $previous = CreditNoteLine::query()
            ->whereNotNull('invoice_line_item_id')
            ->whereHas('creditNote', fn ($q) => $q->where('invoice_id', $invoice->id)->where('status', 'issued'))
            ->get()
            ->groupBy('invoice_line_item_id');
        $issuedTx = $this->issuedCredits($invoice);
        $pending = [];
        $lines = [];

        foreach ($specs as $i => $spec) {
            $type = $spec['type'] ?? 'invoice_line_item';

            if ($type === 'custom_line_item') {
                $lines[] = $this->customLine($spec, $invoice->currency, "lines.{$i}");

                continue;
            }

            $source = $invoiceLines[$spec['invoice_line_item'] ?? ''] ?? throw BillingException::noSuch("No such invoice line item: ':id'", "lines.{$i}.invoice_line_item", replace: ['id' => $spec['invoice_line_item'] ?? '']);
            $done = $previous->get($source->id, collect());
            $creditedTx = $issuedTx;

            foreach ($pending[$source->id]['credits'] ?? [] as $id => $value) {
                $creditedTx[$id] = ($creditedTx[$id] ?? 0) + $value;
            }

            $creditedAmount = $done->sum('amount') + ($pending[$source->id]['amount'] ?? 0);
            $creditedQuantity = $done->sum('quantity') + ($pending[$source->id]['quantity'] ?? 0);
            $line = $this->invoiceLine($source, $spec, $creditedAmount, $creditedQuantity, $done, $creditedTx, "lines.{$i}");
            foreach ($line->pretax_credit_amounts ?? [] as $entry) {
                $pending[$source->id]['credits'][$entry['credit_balance_transaction']] = ($pending[$source->id]['credits'][$entry['credit_balance_transaction']] ?? 0) + $entry['amount'];
            }

            $pending[$source->id]['amount'] = ($pending[$source->id]['amount'] ?? 0) + $line->amount;
            $pending[$source->id]['quantity'] = ($pending[$source->id]['quantity'] ?? 0) + (int) $line->quantity;
            $lines[] = $line;
        }

        return $lines;
    }

    /** Credits part of one invoice line, by quantity or by (pre-discount, pre-tax) amount. */
    private function invoiceLine(InvoiceLineItem $source, array $spec, int $creditedAmount, int $creditedQuantity, $done, array $creditedTx, string $param): CreditNoteLine
    {
        $sourceAmount = $source->chargedAmount();

        if (isset($spec['quantity']) === isset($spec['amount']) || $sourceAmount === 0) {
            throw BillingException::invalid('Credit an invoice line by exactly one of quantity and amount.', $param);
        }

        $leftAmount = $sourceAmount - $creditedAmount;

        if (isset($spec['quantity'])) {
            $quantity = (int) $spec['quantity'];

            if ($quantity < 1 || $quantity > $source->quantity - $creditedQuantity) {
                throw BillingException::invalid('The quantity exceeds what is left to credit on this invoice line.', "{$param}.quantity");
            }

            $amount = $quantity === $source->quantity - $creditedQuantity ? $leftAmount : $this->scale($sourceAmount, $quantity, $source->quantity);
        } else {
            $quantity = null;
            $amount = (int) $spec['amount'];
        }

        $sameSign = $sourceAmount > 0 ? ($amount >= 1 && $amount <= $leftAmount) : ($amount <= -1 && $amount >= $leftAmount);

        if (! $sameSign) {
            throw BillingException::invalid('The amount exceeds what is left to credit on this invoice line (:leftAmount).', "{$param}.amount", replace: ['leftAmount' => $leftAmount]);
        }

        $closing = $amount === $leftAmount;
        $discount = $closing ? $source->discount_amount - $done->sum('discount_amount') : $this->scale($source->discount_amount, $amount, $sourceAmount);
        $tax = $closing ? $source->tax_amount - $done->sum('tax_amount') : $this->scale($source->tax_amount, $amount, $sourceAmount);

        $credits = $this->lineCredits($source, $amount, $sourceAmount, $closing, $creditedTx, $discount);

        return new CreditNoteLine([
            'type' => 'invoice_line_item',
            'invoice_line_item_id' => $source->id,
            'description' => $source->description,
            'quantity' => $quantity,
            'unit_amount' => $source->unit_amount,
            'amount' => $amount,
            'discount_amount' => $discount,
            'pretax_credit_amounts' => $credits ?: null,
            'tax_rate_ids' => $source->tax_rate_ids,
            'taxes' => array_map(fn (array $t) => ['amount' => $this->scale($t['amount'], $amount, $sourceAmount)] + $t, $source->taxes ?? []) ?: null,
            'tax_amount' => $tax,
        ]);
    }

    /**
     * The share of the credit grants that paid for the source line that this part of it carries: proportional per
     * grant application, the closing part takes what is left. Never more than the line has left after its discount.
     *
     * @param  array<string, int>  $creditedTx  already credited per applied credit transaction
     * @return list<array{amount: int, credit_balance_transaction: string, type: string}>
     */
    private function lineCredits(InvoiceLineItem $source, int $amount, int $sourceAmount, bool $closing, array $creditedTx, int $discount): array
    {
        $entries = [];

        foreach ($source->pretax_credit_amounts ?? [] as $entry) {
            $left = $entry['amount'] - ($creditedTx[$entry['credit_balance_transaction']] ?? 0);
            $share = $closing ? $left : min($left, $this->scale($entry['amount'], $amount, $sourceAmount));

            if ($share > 0) {
                $entries[] = ['amount' => $share] + $entry;
            }
        }

        $over = $discount + array_sum(array_column($entries, 'amount')) - $amount;

        for ($i = count($entries) - 1; $over > 0 && $i >= 0; $i--) {
            $cut = min($over, $entries[$i]['amount']);
            $entries[$i]['amount'] -= $cut;
            $over -= $cut;
        }

        return array_values(array_filter($entries, fn (array $e) => $e['amount'] > 0));
    }

    /**
     * @param  iterable<CreditNoteLine>  $lines
     * @return array<string, int>
     */
    private function creditsByTransaction(iterable $lines): array
    {
        $sum = [];

        foreach ($lines as $line) {
            foreach ($line->pretax_credit_amounts ?? [] as $entry) {
                $sum[$entry['credit_balance_transaction']] = ($sum[$entry['credit_balance_transaction']] ?? 0) + $entry['amount'];
            }
        }

        return $sum;
    }

    /**
     * @param  list<CreditNoteLine>  $lines
     * @return list<array{amount: int, credit_balance_transaction: string, type: string}>
     */
    private function aggregateCredits(array $lines): array
    {
        $sum = $this->creditsByTransaction($lines);

        return array_map(
            fn (string $id, int $amount) => ['amount' => $amount, 'credit_balance_transaction' => $id, 'type' => 'credit_balance_transaction'],
            array_keys($sum),
            $sum,
        );
    }

    /** @param  array<string, mixed>  $spec */
    private function customLine(array $spec, string $currency, string $param): CreditNoteLine
    {
        $quantity = (int) ($spec['quantity'] ?? 1);
        $unit = (int) ($spec['unit_amount'] ?? -1);

        if ($unit < 0 || $quantity < 1 || empty($spec['description'])) {
            throw BillingException::invalid('A custom line needs a description, a quantity of at least 1 and a non-negative unit_amount.', $param);
        }

        $amount = Amount::mul($unit, $quantity);
        $rateIds = $this->invoices->resolveTaxRates($spec['tax_rates'] ?? []);
        $tax = $rateIds
            ? (new TaxCalculator)->calculate([['amount' => $amount, 'tax_rates' => TaxRate::query()->whereIn('id', $rateIds)->get()]])['lines'][0]
            : null;

        return new CreditNoteLine([
            'type' => 'custom_line_item',
            'description' => $spec['description'],
            'quantity' => $quantity,
            'unit_amount' => $unit,
            'amount' => $amount,
            'tax_rate_ids' => $rateIds ?: null,
            'taxes' => $tax['tax_amounts'] ?? null,
            'tax_amount' => $tax['tax_exclusive'] ?? 0,
        ]);
    }

    /**
     * A flat amount: what the note credits in total, so the line also carries the credit share of the invoice's
     * grant applications that this part of the invoice total stands for (its `amount` is gross of that credit).
     */
    private function flatLine(Invoice $invoice, int $total): CreditNoteLine
    {
        $credits = $this->flatCredits($invoice, $total);
        $amount = $total + array_sum(array_column($credits, 'amount'));

        return new CreditNoteLine([
            'type' => 'custom_line_item', 'description' => 'Credit', 'quantity' => 1, 'unit_amount' => $amount, 'amount' => $amount,
            'pretax_credit_amounts' => $credits ?: null,
        ]);
    }

    /**
     * Each application of the invoice still holding credit gives the fraction `$total / left to credit` of what is
     * left of it (rounded like line shares); a note crediting everything that is left takes all of it.
     *
     * @return list<array{amount: int, credit_balance_transaction: string, type: string}>
     */
    private function flatCredits(Invoice $invoice, int $total): array
    {
        $left = $invoice->total - (int) CreditNote::query()->where('invoice_id', $invoice->id)->where('status', 'issued')->sum('total');
        $taken = $this->issuedCredits($invoice);
        $entries = [];

        if ($left < 1 || $total < 1) {
            return [];
        }

        foreach ($invoice->lines()->orderBy('id')->get() as $line) {
            foreach ($line->pretax_credit_amounts ?? [] as $entry) {
                $rest = $entry['amount'] - ($taken[$entry['credit_balance_transaction']] ?? 0);
                $share = $total >= $left ? $rest : min($rest, $this->scale($rest, $total, $left));

                $share > 0 && $entries[] = ['amount' => $share] + $entry;
            }
        }

        return $entries;
    }

    /**
     * Credit already given back per applied credit transaction, read from the ledger: a voided note that could only
     * take back part of what it restored (the customer spent the rest) still counts for that part.
     *
     * @return array<string, int>
     */
    private function issuedCredits(Invoice $invoice): array
    {
        return app(CreditGrantService::class)->restoredByCreditNotes($invoice);
    }

    /**
     * refunds[] (Stripe's {refund, amount_refunded}) must name a pending or succeeded refund of money paid on this
     * invoice, and the issued notes of the invoice never claim more of one refund than its amount; refund_reference
     * may also be a refund made outside billing, and is checked the same way when it names a recorded one. The refund
     * rows are locked on creation (under the invoice lock), so a concurrent note or status change cannot slip past.
     *
     * @return list<array{id: string, amount: int, status: string, reference: ?string}>
     */
    private function refunds(Invoice $invoice, array $data, bool $lock): array
    {
        $refunds = [];

        foreach ($data['refunds'] ?? [] as $i => $refund) {
            $refunds[] = ['amount' => (int) ($refund['amount_refunded'] ?? 0), 'reference' => $refund['refund'] ?? null, 'param' => "refunds.{$i}.refund", 'named' => true];
        }

        if (($data['refund_amount'] ?? 0) > 0) {
            $refunds[] = ['amount' => (int) $data['refund_amount'], 'reference' => $data['refund_reference'] ?? null, 'param' => 'refund_reference', 'named' => false];
        }

        $claims = [];

        foreach ($refunds as $refund) {
            if ($refund['amount'] < 1) {
                throw BillingException::invalid('Refund amounts must be at least 1.', 'refund_amount');
            }

            $named = $this->namedRefund($invoice, $refund['reference'], $refund['param'], $lock);

            if ($named === null && $refund['named']) {
                throw BillingException::noSuch("No such refund: ':id'", $refund['param'], replace: ['id' => (string) $refund['reference']]);
            }

            if ($named !== null) {
                $claims[$named->id] ??= ['refund' => $named, 'amount' => 0, 'param' => $refund['param']];
                $claims[$named->id]['amount'] += $refund['amount'];
            }
        }

        foreach ($claims as $claim) {
            $named = $claim['refund'];
            $claimed = CreditNote::query()->where('invoice_id', $invoice->id)->where('status', 'issued')->whereNotNull('refunds')->pluck('refunds')
                ->flatten(1)->filter(fn ($entry) => in_array($entry['reference'] ?? null, [$named->id, $named->reference], true))
                ->sum(fn ($entry) => (int) ($entry['amount'] ?? 0));

            if ($claimed + $claim['amount'] > $named->amount) {
                throw new BillingException('Credit notes cannot claim more of refund :id than its amount (:left left to claim).', param: $claim['param'], errorCode: 'credit_note_refund_exceeds_refund', replace: ['id' => $named->id, 'left' => max(0, $named->amount - $claimed)]);
            }
        }

        return array_map(fn (array $r) => ['id' => 'cnrf_'.strtolower((string) Str::ulid()), 'amount' => $r['amount'], 'status' => 'recorded', 'reference' => $r['reference']], $refunds);
    }

    /** The refund a refunds[] entry or refund_reference names (its re_ id, else its reference), checked against the invoice. */
    private function namedRefund(Invoice $invoice, ?string $name, string $param, bool $lock): ?Refund
    {
        if (blank($name)) {
            return null;
        }

        $find = fn (string $column) => Refund::query()->where($column, $name)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $refund = $find('id') ?? $find('reference');

        if ($refund === null) {
            return null;
        }

        $payment = Payment::query()->find($refund->payment_id);

        if ($payment?->invoice_id !== $invoice->id || $refund->currency !== $invoice->currency || $payment->status !== PaymentStatus::Succeeded || ! $payment->reachedLedger()) {
            throw new BillingException('Refund :id does not return money paid on this invoice.', param: $param, errorCode: 'credit_note_refund_not_on_invoice', replace: ['id' => $refund->id]);
        }

        if (! $refund->status->holdsAmount()) {
            throw new BillingException('Refund :id is :status; a credit note can only name a pending or succeeded refund.', param: $param, errorCode: 'credit_note_refund_not_creditable', replace: ['id' => $refund->id, 'status' => $refund->status->value]);
        }

        return $refund;
    }

    /**
     * @param  list<CreditNoteLine>  $lines
     * @return list<array{amount: int, inclusive: bool, tax_rate: string}>
     */
    private function aggregateTaxes(array $lines): array
    {
        $sum = [];

        foreach ($lines as $line) {
            foreach ($line->taxes ?? [] as $tax) {
                $key = $tax['tax_rate'].($tax['inclusive'] ? ':i' : ':e');
                $sum[$key] ??= ['amount' => 0, 'inclusive' => $tax['inclusive'], 'tax_rate' => $tax['tax_rate']];
                $sum[$key]['amount'] += $tax['amount'];
            }
        }

        return array_values($sum);
    }

    private function scale(int $value, int $numerator, int $denominator): int
    {
        return PriceCalculator::round(bcdiv(bcmul((string) $value, (string) $numerator, 0), (string) $denominator, 12));
    }
}
