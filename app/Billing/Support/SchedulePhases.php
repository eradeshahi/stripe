<?php

namespace App\Billing\Support;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\DiscountService;
use App\Models\Price;
use App\Models\TaxRate;
use Carbon\CarbonImmutable;

/**
 * Turns the phases of a schedule request into stored phase rows: resolves every reference through scoped
 * queries, computes the start/end timestamps and enforces the structural rules.
 */
class SchedulePhases
{
    public const MAX_PHASES = 10;

    private const PRORATION = ['create_prorations', 'none', 'always_invoice'];

    public function __construct(private readonly DiscountService $discounts) {}

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  ?CarbonImmutable  $anchor  the subscription's billing cycle anchor; defaults to $start
     * @param  ?string  $currency  the schedule's currency when it is already fixed; otherwise phases[0][currency], the customer's, the first price's
     * @return array{phases: list<array<string, mixed>>, currency: string}
     */
    public function build(array $specs, CarbonImmutable $start, int $firstPosition = 0, ?string $currency = null, ?CarbonImmutable $anchor = null, ?string $customerCurrency = null): array
    {
        $anchor ??= $start;

        if ($specs !== [] && $currency === null) {
            $currency = $this->firstCurrency(array_values($specs)[0], $customerCurrency);
        }

        if ($specs === [] || count($specs) + $firstPosition > self::MAX_PHASES) {
            throw BillingException::invalid('A schedule needs between 1 and :max phases.', 'phases', replace: ['max' => self::MAX_PHASES]);
        }

        $rows = [];

        foreach (array_values($specs) as $i => $spec) {
            $given = isset($spec['start_date']) ? CarbonImmutable::createFromTimestampUTC((int) $spec['start_date']) : null;

            if ($given && ! $given->equalTo($start)) {
                throw BillingException::invalid('phases[:i][start_date] must equal the end of the previous phase.', "phases[{$i}][start_date]", replace: ['i' => $i]);
            }

            if (($spec['billing_cycle_anchor'] ?? null) === 'phase_start') {
                $anchor = $start;
            }

            if (isset($spec['currency']) && strtolower($spec['currency']) !== $currency) {
                throw BillingException::invalid('All phases of a schedule must use the same currency (:currency).', "phases[{$i}][currency]", replace: ['currency' => $currency]);
            }

            $rows[] = $this->row($spec, $start, $i, $firstPosition + $i, $anchor, $currency);
            $start = end($rows)['end_date'];
        }

        return ['phases' => $rows, 'currency' => $currency];
    }

    /** @param  array<string, mixed>  $spec */
    private function firstCurrency(array $spec, ?string $customerCurrency): string
    {
        if (isset($spec['currency'])) {
            return strtolower($spec['currency']);
        }

        if ($customerCurrency) {
            return $customerCurrency;
        }

        $id = (string) ($spec['items'][0]['price'] ?? '');

        return Price::query()->find($id)?->currency
            ?? throw BillingException::noSuch("No such price: ':id'", 'phases[0][items]', replace: ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function row(array $spec, CarbonImmutable $start, int $i, int $position, CarbonImmutable $anchor, string $currency): array
    {
        [$items, $interval] = $this->items($spec['items'] ?? [], $i, $currency);
        [$end, $iterations, $duration] = $this->end($spec, $start, $interval, $i, $anchor);

        $trialEnd = isset($spec['trial_end']) ? CarbonImmutable::createFromTimestampUTC((int) $spec['trial_end']) : null;

        if ($trialEnd && ($trialEnd->lessThanOrEqualTo($start) || $trialEnd->greaterThan($end))) {
            throw BillingException::invalid('phases[:i][trial_end] must fall inside the phase.', "phases[{$i}][trial_end]", replace: ['i' => $i]);
        }

        $method = $spec['collection_method'] ?? null;

        if ($method !== null && CollectionMethod::tryFrom($method) === null) {
            throw BillingException::invalid('Invalid collection_method.', "phases[{$i}][collection_method]");
        }

        foreach ([['billing_cycle_anchor', ['automatic', 'phase_start']], ['proration_behavior', self::PRORATION]] as [$field, $allowed]) {
            if (isset($spec[$field]) && ! in_array($spec[$field], $allowed, true)) {
                throw BillingException::invalid('Invalid :field.', "phases[{$i}][{$field}]", replace: ['field' => $field]);
            }
        }

        return [
            'position' => $position,
            'start_date' => $start,
            'end_date' => $end,
            'items' => $items,
            'add_invoice_items' => $this->addInvoiceItems($spec['add_invoice_items'] ?? [], $currency, $i),
            'discounts' => $this->discountSpecs($spec['discounts'] ?? [], "phases[{$i}][discounts]"),
            'billing_cycle_anchor' => $spec['billing_cycle_anchor'] ?? null,
            'collection_method' => $method,
            'default_payment_method' => $spec['default_payment_method'] ?? null,
            'default_tax_rates' => $this->taxRates($spec['default_tax_rates'] ?? []) ?: null,
            'description' => $spec['description'] ?? null,
            'days_until_due' => isset($spec['invoice_settings']['days_until_due']) ? (int) $spec['invoice_settings']['days_until_due'] : null,
            'metadata' => $this->metadata($spec['metadata'] ?? null) ?: null,
            'proration_behavior' => $spec['proration_behavior'] ?? 'create_prorations',
            'trial_end' => $trialEnd,
            'iterations' => $iterations,
            'duration' => $duration,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: array{RecurringInterval, int}}
     */
    private function items(array $items, int $i, string $currency): array
    {
        if ($items === [] || count($items) > 20) {
            throw BillingException::invalid('Each phase needs between 1 and 20 items.', "phases[{$i}][items]");
        }

        $stored = [];
        $reference = null;

        foreach ($items as $item) {
            $id = (string) ($item['price'] ?? '');
            $price = Price::query()->with('product')->find($id)
                ?? throw BillingException::noSuch("No such price: ':id'", "phases[{$i}][items]", replace: ['id' => $id]);
            $price->assertUsable();

            if (! $price->isRecurring()) {
                throw BillingException::invalid('Price :id is not recurring.', "phases[{$i}][items]", replace: ['id' => $price->id]);
            }

            $reference ??= $price;

            $price->assertCurrency($currency, "phases[{$i}][items]");

            if (! $price->sameIntervalAs($reference)) {
                throw BillingException::invalid('All items of a phase must share one billing interval.', "phases[{$i}][items]");
            }

            if (collect($stored)->contains('price', $price->id)) {
                throw BillingException::invalid('Price :id appears twice in a phase.', "phases[{$i}][items]", replace: ['id' => $price->id]);
            }

            if ($price->isMetered() && isset($item['quantity'])) {
                throw BillingException::invalid('quantity cannot be set on metered prices.', "phases[{$i}][items]");
            }

            $stored[] = [
                'price' => $price->id,
                'quantity' => $price->isMetered() ? null : (int) ($item['quantity'] ?? 1),
                'metadata' => $this->metadata($item['metadata'] ?? null),
                'tax_rates' => $this->taxRates($item['tax_rates'] ?? []),
                'discounts' => $this->discountSpecs($item['discounts'] ?? [], "phases[{$i}][items][discounts]"),
            ];
        }

        return [$stored, [$reference->recurring_interval, $reference->recurring_interval_count]];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array{RecurringInterval, int}  $billing
     * @return array{0: CarbonImmutable, 1: ?int, 2: ?array{interval: string, interval_count: int}}
     */
    private function end(array $spec, CarbonImmutable $start, array $billing, int $i, CarbonImmutable $anchor): array
    {
        $given = array_filter(array_intersect_key($spec, array_flip(['end_date', 'iterations', 'duration'])), fn ($v) => $v !== null);

        if (count($given) !== 1) {
            throw BillingException::invalid('phases[:i] needs exactly one of end_date, iterations and duration.', "phases[{$i}]", replace: ['i' => $i]);
        }

        if (isset($given['end_date'])) {
            return [$this->afterStart(CarbonImmutable::createFromTimestampUTC((int) $given['end_date']), $start, $i), null, null];
        }

        if (isset($given['iterations'])) {
            $iterations = (int) $given['iterations'];

            if ($iterations < 1 || $iterations > 600) {
                throw BillingException::invalid('iterations must be between 1 and 600.', "phases[{$i}][iterations]");
            }

            return [$this->cycleEnd($anchor, $start, $billing, $iterations), $iterations, null];
        }

        $interval = RecurringInterval::tryFrom((string) ($given['duration']['interval'] ?? ''));
        $count = (int) ($given['duration']['interval_count'] ?? 1);

        if (! $interval || $count < 1 || $count > 600) {
            throw BillingException::invalid('duration needs a valid interval and an interval_count of at least 1.', "phases[{$i}][duration]");
        }

        return [$this->afterStart($interval->add($start, $count), $start, $i), null, ['interval' => $interval->value, 'interval_count' => $count]];
    }

    /**
     * Iterations count billing cycles: a phase that starts on a period end of the anchor ends on one too
     * (anchor Jan 31: Feb 28 + 1 cycle = Mar 31, not Mar 28).
     *
     * @param  array{RecurringInterval, int}  $billing
     */
    private function cycleEnd(CarbonImmutable $anchor, CarbonImmutable $start, array $billing, int $iterations): CarbonImmutable
    {
        [$interval, $count] = $billing;

        if ($anchor->lessThanOrEqualTo($start)) {
            for ($k = 0; ($at = $interval->add($anchor, $count * $k))->lessThanOrEqualTo($start); $k++) {
                if ($at->equalTo($start)) {
                    return $interval->add($anchor, $count * ($k + $iterations));
                }
            }
        }

        return $interval->add($start, $count * $iterations);
    }

    /** Empty values are kept: on entering a phase they unset the key on the subscription. */
    private function metadata(?array $metadata): array
    {
        return array_map(fn ($v) => (string) $v, $metadata ?? []);
    }

    private function afterStart(CarbonImmutable $end, CarbonImmutable $start, int $i): CarbonImmutable
    {
        if ($end->lessThanOrEqualTo($start)) {
            throw BillingException::invalid('phases[:i] must end after it starts.', "phases[{$i}][end_date]", replace: ['i' => $i]);
        }

        return $end;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{price: string, quantity: int}>
     */
    private function addInvoiceItems(array $items, string $currency, int $i): array
    {
        $stored = [];

        foreach ($items as $item) {
            $id = (string) ($item['price'] ?? '');
            $price = Price::query()->find($id) ?? throw BillingException::noSuch("No such price: ':id'", "phases[{$i}][add_invoice_items]", replace: ['id' => $id]);

            $price->assertCurrency($currency, "phases[{$i}][add_invoice_items]");

            $stored[] = ['price' => $price->id, 'quantity' => (int) ($item['quantity'] ?? 1)];
        }

        return $stored;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, string>>
     */
    public function discountSpecs(array $entries, string $param): array
    {
        $stored = [];

        foreach ($entries as $entry) {
            if (! empty($entry['discount'])) {
                throw new BillingException('Reusing an existing discount is not supported; pass a coupon or promotion_code.', param: $param, errorCode: 'parameter_unsupported');
            }

            $this->discounts->resolve($entry['coupon'] ?? null, $entry['promotion_code'] ?? null);
            $stored[] = array_filter(['coupon' => $entry['coupon'] ?? null, 'promotion_code' => $entry['promotion_code'] ?? null]);
        }

        return $stored;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function taxRates(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $rate = TaxRate::query()->find($id) ?? throw BillingException::noSuch("No such tax rate: ':id'", 'tax_rates', replace: ['id' => $id]);
            $resolved[] = $rate->id;
        }

        return array_values(array_unique($resolved));
    }
}
