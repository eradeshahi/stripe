<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Billing\Support\Patch;
use App\Models\CreditBalanceTransaction;
use App\Models\CreditGrant;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Price;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Billing credit grants and their ledger. A grant's balance is the sum of its credit_balance_transactions
 * (granted and re-credited amounts minus applied, expired and voided ones); nothing else stores it.
 */
class CreditGrantService
{
    public const CATEGORIES = ['paid', 'promotional'];

    public const SCOPES = ['metered', 'all'];

    public function __construct(private readonly EventRecorder $events) {}

    /**
     * @param  array{amount: int, currency: string, category: string, scope?: string, priority?: int, name?: ?string, effective_at?: ?CarbonImmutable, expires_at?: ?CarbonImmutable, metadata?: array<string, string>}  $data
     */
    public function create(Customer $customer, array $data): CreditGrant
    {
        $effective = $data['effective_at'] ?? CarbonImmutable::now();
        $expires = $data['expires_at'] ?? null;

        if ($data['amount'] < 1 || $data['amount'] > Amount::MAX) {
            throw BillingException::invalid('The grant amount must be a positive integer in the smallest currency unit.', 'amount');
        }

        $this->assertExpiry($expires, $effective);

        return DB::transaction(function () use ($customer, $data, $effective, $expires): CreditGrant {
            $grant = CreditGrant::create([
                'customer_id' => $customer->id,
                'name' => $data['name'] ?? null,
                'category' => $data['category'],
                'amount' => $data['amount'],
                'currency' => strtolower($data['currency']),
                'scope' => $data['scope'] ?? 'metered',
                'priority' => $data['priority'] ?? 50,
                'effective_at' => $effective,
                'expires_at' => $expires,
                'metadata' => $data['metadata'] ?? null,
            ]);

            $this->events->record('billing.credit_grant.created', $grant);
            $this->ledger($grant, 'credit', 'granted', $grant->amount, ['effective_at' => $effective]);

            return $grant;
        });
    }

    /**
     * @param  array{expires_at?: ?CarbonImmutable, metadata?: array<string, mixed>|string|null}  $data
     */
    public function update(CreditGrant $grant, array $data): CreditGrant
    {
        return $this->mutate($grant, function (CreditGrant $grant) use ($data): void {
            if (array_key_exists('expires_at', $data)) {
                if ($grant->isVoided() || $grant->isExpired()) {
                    throw new BillingException("Credit grant {$grant->id} is already ".($grant->isVoided() ? 'voided' : 'expired').' and its expiry cannot change.', param: 'expires_at', errorCode: 'credit_grant_not_active');
                }

                $this->assertExpiry($data['expires_at'], $grant->effective_at);
                $grant->expires_at = $data['expires_at'];
            }

            if (array_key_exists('metadata', $data)) {
                $grant->metadata = Patch::metadata($grant->metadata, $data['metadata']) ?: null;
            }
        });
    }

    /** Ends the grant now; whatever is left of it is written off. */
    public function expire(CreditGrant $grant): CreditGrant
    {
        return $this->mutate($grant, function (CreditGrant $grant): void {
            if ($grant->isVoided()) {
                throw new BillingException("Credit grant {$grant->id} is voided and cannot be expired.", errorCode: 'credit_grant_not_active');
            }

            if (! $grant->isExpired()) {
                $grant->expires_at = CarbonImmutable::now();
            }
        });
    }

    /** Removes the unused balance; credits already applied to invoices stay applied. */
    public function void(CreditGrant $grant): CreditGrant
    {
        return $this->mutate($grant, function (CreditGrant $grant): void {
            $grant->voided_at ??= CarbonImmutable::now();
        });
    }

    /**
     * Applies the customer's available grants to a draft invoice that is being finalized: priority first, then the
     * earliest expiry. Credits cover a line's amount after discounts, never more than the invoice total before
     * exclusive tax. Call inside the finalize transaction, after the amounts are computed, then recalculate the
     * invoice so tax applies to what the credits leave.
     *
     * @return array{amount: int, entries: list<array{amount: int, credit_balance_transaction: string, type: string}>}
     */
    public function applyToInvoice(Invoice $invoice): array
    {
        $none = ['amount' => 0, 'entries' => []];
        $cap = $invoice->total - $invoice->tax;

        if ($cap <= 0) {
            return $none;
        }

        $grants = $this->availableGrants($invoice->customer_id, $invoice->currency);

        if ($grants->isEmpty()) {
            return $none;
        }

        $lines = $invoice->lines()->orderBy('id')->get();
        $prices = Price::query()->whereIn('id', $lines->pluck('price_id')->filter()->unique())->get()->keyBy('id');
        $room = $lines->mapWithKeys(fn ($line) => [$line->id => max(0, $line->chargedAmount() - $line->discount_amount)])->all();
        $metered = $lines->mapWithKeys(fn ($line) => [$line->id => (bool) $prices->get($line->price_id)?->isMetered()])->all();
        $entries = [];
        $perLine = [];

        foreach ($grants as $grant) {
            foreach ($lines as $line) {
                $take = min($grant->remaining, $room[$line->id], $cap);

                if ($take < 1 || ! $grant->covers($metered[$line->id])) {
                    continue;
                }

                $transaction = $this->ledger($grant, 'debit', 'applied', $take, [
                    'invoice_id' => $invoice->id, 'invoice_line_item_id' => $line->id,
                ]);
                $entry = ['amount' => $take, 'credit_balance_transaction' => $transaction->id, 'type' => 'credit_balance_transaction'];

                $entries[] = $entry;
                $perLine[$line->id][] = $entry;
                $grant->remaining -= $take;
                $room[$line->id] -= $take;
                $cap -= $take;
            }
        }

        foreach ($lines as $line) {
            if (isset($perLine[$line->id])) {
                $line->update(['pretax_credit_amounts' => $perLine[$line->id]]);
            }
        }

        return ['amount' => array_sum(array_column($entries, 'amount')), 'entries' => $entries];
    }

    /** A voided invoice gives back the credits it consumed (to grants that are still usable; the rest is written off again). */
    public function reverseForInvoice(Invoice $invoice): void
    {
        $applied = CreditBalanceTransaction::query()->where('invoice_id', $invoice->id)->where('kind', 'applied')->get();

        if ($applied->isEmpty()) {
            return;
        }

        $reversed = CreditBalanceTransaction::query()->where('invoice_id', $invoice->id)->where('kind', 'application_invoice_voided')->pluck('reverses_id')->all();

        foreach ($applied->reject(fn ($transaction) => in_array($transaction->id, $reversed, true)) as $transaction) {
            $this->ledger($transaction->creditGrant, 'credit', 'application_invoice_voided', $transaction->amount, [
                'invoice_id' => $invoice->id, 'invoice_line_item_id' => $transaction->invoice_line_item_id, 'reverses_id' => $transaction->id,
            ]);
        }

        CreditGrant::query()->whereKey($applied->pluck('credit_grant_id')->unique())->get()->each(fn (CreditGrant $grant) => $this->close($grant));
    }

    /** Writes off the balance of grants whose expiry has passed (the ledger entry; availability never depends on it). */
    public function sweepExpired(?string $customerId = null): void
    {
        CreditGrant::query()
            ->whereNull('closed_at')->whereNull('voided_at')->where('expires_at', '<=', now())
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->pluck('id')
            ->each(function (string $id): void {
                try {
                    DB::transaction(function () use ($id): void {
                        $grant = CreditGrant::query()->find($id);

                        if ($grant) {
                            $this->lockCustomer($grant->customer_id);
                            $this->close($grant->refresh());
                        }
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    /**
     * Balance per currency over the customer's grants, optionally narrowed to one currency or to grants usable
     * for a scope. "available" is what invoices can use now; "ledger" also counts grants that start later.
     *
     * @return list<array{currency: string, available: int, ledger: int}>
     */
    public function summary(Customer $customer, ?string $currency = null, ?string $scope = null): array
    {
        $this->sweepExpired($customer->id);

        $grants = CreditGrant::query()->where('customer_id', $customer->id)->whereNull('voided_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($currency, fn ($q) => $q->where('currency', strtolower($currency)))
            ->when($scope === 'all', fn ($q) => $q->where('scope', 'all'))
            ->get();

        $remaining = $this->remainingFor($grants->pluck('id')->all());
        $balances = [];

        foreach ($grants as $grant) {
            $balances[$grant->currency] ??= ['currency' => $grant->currency, 'available' => 0, 'ledger' => 0];
            $balances[$grant->currency]['ledger'] += $remaining[$grant->id] ?? 0;
            $balances[$grant->currency]['available'] += $grant->isAvailable() ? ($remaining[$grant->id] ?? 0) : 0;
        }

        if ($currency && $balances === []) {
            $balances[strtolower($currency)] = ['currency' => strtolower($currency), 'available' => 0, 'ledger' => 0];
        }

        return array_values($balances);
    }

    public function remaining(CreditGrant $grant, bool $locking = false): int
    {
        return $this->remainingFor([$grant->id], $locking)[$grant->id] ?? 0;
    }

    /** @return Collection<int, CreditGrant> grants with a `remaining` attribute, in the order they are consumed */
    private function availableGrants(string $customerId, string $currency): Collection
    {
        $grants = CreditGrant::query()
            ->where('customer_id', $customerId)->where('currency', $currency)
            ->whereNull('voided_at')->where('effective_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->lockForUpdate()->get();

        $remaining = $this->remainingFor($grants->pluck('id')->all(), locking: true);

        return $grants
            ->each(fn (CreditGrant $grant) => $grant->remaining = $remaining[$grant->id] ?? 0)
            ->filter(fn (CreditGrant $grant) => $grant->remaining > 0)
            ->sort(fn (CreditGrant $a, CreditGrant $b) => [$a->priority, $a->expires_at?->getTimestamp() ?? PHP_INT_MAX, $a->created_at, $a->id]
                <=> [$b->priority, $b->expires_at?->getTimestamp() ?? PHP_INT_MAX, $b->created_at, $b->id])
            ->values();
    }

    /**
     * A decision that spends or writes off credit must read the ledger with a locking read: on MySQL's repeatable read a
     * plain SUM inside a transaction that already read something (a renewal rolling a period) uses an older snapshot
     * and misses what a concurrent invoice just applied, spending the same credit twice.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function remainingFor(array $ids, bool $locking = false): array
    {
        if ($ids === []) {
            return [];
        }

        if ($locking) {
            return CreditBalanceTransaction::query()->whereIn('credit_grant_id', $ids)->lockForUpdate()->get(['credit_grant_id', 'type', 'amount'])
                ->groupBy('credit_grant_id')
                ->map(fn ($rows) => (int) $rows->sum(fn ($row) => $row->type === 'credit' ? $row->amount : -$row->amount))->all();
        }

        return CreditBalanceTransaction::query()->whereIn('credit_grant_id', $ids)
            ->selectRaw("credit_grant_id, SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END) AS remaining")
            ->groupBy('credit_grant_id')->pluck('remaining', 'credit_grant_id')
            ->map(fn ($value) => (int) $value)->all();
    }

    /** @param  array<string, mixed>  $extra */
    private function ledger(CreditGrant $grant, string $type, string $kind, int $amount, array $extra = []): CreditBalanceTransaction
    {
        $transaction = CreditBalanceTransaction::create([
            'customer_id' => $grant->customer_id,
            'credit_grant_id' => $grant->id,
            'type' => $type,
            'kind' => $kind,
            'amount' => $amount,
            'currency' => $grant->currency,
            'effective_at' => CarbonImmutable::now(),
        ] + $extra);

        $this->events->record('billing.credit_balance_transaction.created', $transaction);

        return $transaction;
    }

    /** Writes off what is left of a voided or expired grant. */
    private function close(CreditGrant $grant): void
    {
        $kind = $grant->isVoided() ? 'voided' : ($grant->isExpired() ? 'expired' : null);

        if ($kind === null) {
            return;
        }

        $remaining = $this->remaining($grant, locking: true);

        if ($remaining > 0) {
            $this->ledger($grant, 'debit', $kind, $remaining);
        }

        $grant->closed_at ??= CarbonImmutable::now();
        $grant->save();
    }

    /** @param  callable(CreditGrant): void  $change  edits the locked grant; the grant is then saved, closed if inactive, and announced */
    private function mutate(CreditGrant $grant, callable $change): CreditGrant
    {
        return DB::transaction(function () use ($grant, $change): CreditGrant {
            $this->lockCustomer($grant->customer_id);
            $grant = CreditGrant::query()->findOrFail($grant->id);
            $before = $grant->toResource()->resolve();

            $change($grant);
            $grant->save();
            $this->close($grant);

            $previous = Patch::previous($before, $grant->refresh()->toResource()->resolve());

            if ($previous !== []) {
                $this->events->record('billing.credit_grant.updated', $grant, $previous);
            }

            return $grant;
        });
    }

    private function lockCustomer(string $customerId): void
    {
        Customer::withTrashed()->lockForUpdate()->find($customerId);
    }

    private function assertExpiry(?CarbonImmutable $expires, CarbonImmutable $effective): void
    {
        if ($expires !== null && ($expires->lessThanOrEqualTo(now()) || $expires->lessThanOrEqualTo($effective))) {
            throw BillingException::invalid('expires_at must be in the future and after effective_at.', 'expires_at');
        }
    }
}
