<?php

namespace Tests\Feature\Credits;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Services\CreditGrantService;
use App\Models\CreditGrant;
use App\Models\Event;
use Tests\TestCase;

class CreditGrantsTest extends TestCase
{
    use MeteredSetup;

    private function summary(string $customerId, array $query = []): array
    {
        return $this->getJson('/v1/billing/credit_balance_summary?'.http_build_query(['customer' => $customerId] + $query), $this->apiHeaders())
            ->assertOk()->json('balances');
    }

    public function test_grant_endpoints_ledger_and_events(): void
    {
        $this->freezeTime();
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();

        $grant = $this->grant($customer, 5000, [
            'name' => 'Welcome', 'category' => 'paid', 'priority' => 10, 'metadata' => ['source' => 'sales'],
            'expires_at' => now()->addDays(30)->getTimestamp(),
        ]);

        $this->assertStringStartsWith('credgr_', $grant['id']);
        $this->assertSame('billing.credit_grant', $grant['object']);
        $this->assertSame(['type' => 'monetary', 'monetary' => ['currency' => 'usd', 'value' => 5000]], $grant['amount']);
        $this->assertSame(['scope' => ['price_type' => 'metered']], $grant['applicability_config']);
        $this->assertSame([10, 'paid', 'Welcome', null], [$grant['priority'], $grant['category'], $grant['name'], $grant['voided_at']]);

        $this->postJson("/v1/billing/credit_grants/{$grant['id']}", ['metadata' => ['source' => 'support'], 'expires_at' => now()->addDays(60)->getTimestamp()], $headers)
            ->assertOk()->assertJsonPath('metadata.source', 'support')->assertJsonPath('expires_at', now()->addDays(60)->getTimestamp());
        $this->postJson("/v1/billing/credit_grants/{$grant['id']}", ['amount' => ['value' => 1]], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $other = $this->makeCustomer(['email' => 'other@example.com']);
        $this->grant($other, 700, ['applicability_config' => ['scope' => ['price_type' => 'all']]]);
        $this->getJson('/v1/billing/credit_grants', $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/v1/billing/credit_grants?customer={$customer->id}", $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $grant['id']);
        $this->getJson("/v1/billing/credit_grants/{$grant['id']}?expand[]=customer", $headers)->assertOk()->assertJsonPath('customer.id', $customer->id);

        $this->postJson("/v1/billing/credit_grants/{$grant['id']}/expire", [], $headers)->assertOk();
        $this->assertSame(now()->getTimestamp(), $this->getJson("/v1/billing/credit_grants/{$grant['id']}", $headers)->json('expires_at'));
        $this->postJson("/v1/billing/credit_grants/{$grant['id']}", ['expires_at' => now()->addDay()->getTimestamp()], $headers)->assertStatus(400)->assertJsonPath('error.code', 'credit_grant_not_active');

        $voided = $this->grant($customer, 300);
        $this->postJson("/v1/billing/credit_grants/{$voided['id']}/void", [], $headers)->assertOk()->assertJson(['voided_at' => now()->getTimestamp()]);
        $this->postJson("/v1/billing/credit_grants/{$voided['id']}/void", [], $headers)->assertOk();
        $this->postJson("/v1/billing/credit_grants/{$voided['id']}/expire", [], $headers)->assertStatus(400);

        // granted, then written off as expired or voided
        $ledger = $this->getJson("/v1/billing/credit_balance_transactions?customer={$customer->id}", $headers)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(
            [[$grant['id'], 'credit', 5000], [$grant['id'], 'debit', 5000], [$voided['id'], 'credit', 300], [$voided['id'], 'debit', 300]],
            array_map(fn ($t) => [$t['credit_grant'], $t['type'], $t['credit']['amount']['monetary']['value'] ?? $t['debit']['amount']['monetary']['value']], $ledger),
        );
        $this->assertSame('credits_expired', collect($ledger)->first(fn ($t) => $t['credit_grant'] === $grant['id'] && $t['type'] === 'debit')['debit']['type']);
        $this->assertSame('credits_voided', collect($ledger)->first(fn ($t) => $t['credit_grant'] === $voided['id'] && $t['type'] === 'debit')['debit']['type']);
        $this->getJson("/v1/billing/credit_balance_transactions/{$ledger[0]['id']}", $headers)->assertOk()->assertJsonPath('id', $ledger[0]['id']);
        $this->getJson("/v1/billing/credit_balance_transactions?customer={$customer->id}&credit_grant={$voided['id']}", $headers)->assertOk()->assertJsonCount(2, 'data');

        $types = Event::query()->pluck('type')->countBy()->all();
        $this->assertSame(3, $types['billing.credit_grant.created']);
        $this->assertSame(3, $types['billing.credit_grant.updated']); // update, expire, void
        $this->assertSame(5, $types['billing.credit_balance_transaction.created']); // 3 granted, 1 expired, 1 voided
    }

    public function test_validation_tenancy_and_scopes(): void
    {
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $body = ['customer' => $customer->id, 'category' => 'paid', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'usd', 'value' => 100]]];

        $this->postJson('/v1/billing/credit_grants', ['customer' => 'cus_nope'] + $body, $headers)->assertStatus(400);
        $this->postJson('/v1/billing/credit_grants', ['amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'usd', 'value' => 0]]] + $body, $headers)->assertStatus(400);
        $this->postJson('/v1/billing/credit_grants', ['category' => 'gift'] + $body, $headers)->assertStatus(400);
        $this->postJson('/v1/billing/credit_grants', ['applicability_config' => ['scope' => ['price_type' => 'prices']]] + $body, $headers)->assertStatus(400);
        $this->postJson('/v1/billing/credit_grants', ['expires_at' => now()->subDay()->getTimestamp()] + $body, $headers)->assertStatus(400)->assertJsonPath('error.param', 'expires_at');
        $this->getJson('/v1/billing/credit_balance_summary', $headers)->assertStatus(400);

        $id = $this->postJson('/v1/billing/credit_grants', $body, $headers)->assertOk()->json('id');
        $this->assertSame('metered', $this->getJson("/v1/billing/credit_grants/{$id}", $headers)->json('applicability_config.scope.price_type'));

        $stranger = $this->apiHeaders(account: $this->createAccount());
        $this->getJson("/v1/billing/credit_grants/{$id}", $stranger)->assertStatus(404);
        $this->postJson("/v1/billing/credit_grants/{$id}/void", [], $stranger)->assertStatus(404);
        $this->getJson('/v1/billing/credit_grants', $this->apiHeaders(livemode: true))->assertOk()->assertJsonCount(0, 'data');

        $reader = $this->restrictedHeaders(['billing_credit_grants' => 'read']);
        $this->getJson("/v1/billing/credit_grants/{$id}", $reader)->assertOk();
        $this->postJson("/v1/billing/credit_grants/{$id}/void", [], $reader)->assertStatus(403);
        $this->getJson("/v1/billing/credit_balance_summary?customer={$customer->id}", $reader)->assertStatus(403);
    }

    public function test_balance_summary_counts_available_and_future_credit_per_currency(): void
    {
        $customer = $this->makeCustomer();

        $this->grant($customer, 1000);
        $this->grant($customer, 400, ['applicability_config' => ['scope' => ['price_type' => 'all']]]);
        $this->grant($customer, 250, ['effective_at' => now()->addDays(5)->getTimestamp()]);
        $this->grant($customer, 900, ['amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'eur', 'value' => 900]]]);
        $this->grant($customer, 77, ['expires_at' => now()->addDay()->getTimestamp()]);
        $this->travel(2)->days();

        $byCurrency = collect($this->summary($customer->id))->keyBy('available_balance.monetary.currency');
        $this->assertSame([1400, 1650], [$byCurrency['usd']['available_balance']['monetary']['value'], $byCurrency['usd']['ledger_balance']['monetary']['value']]);
        $this->assertSame('monetary', $byCurrency['usd']['available_balance']['type']);
        $this->assertSame(900, $byCurrency['eur']['available_balance']['monetary']['value']);

        $this->assertSame(1400, $this->summary($customer->id, ['currency' => 'usd'])[0]['available_balance']['monetary']['value']);
        $this->assertSame(0, $this->summary($customer->id, ['currency' => 'gbp'])[0]['available_balance']['monetary']['value']);
        $this->assertSame(400, $this->summary($customer->id, [
            'currency' => 'usd', 'filter' => ['type' => 'applicability_scope', 'applicability_scope' => ['price_type' => 'all']],
        ])[0]['available_balance']['monetary']['value']);
    }

    public function test_grant_covers_metered_usage_at_renewal_before_the_customer_balance(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->meteredSubscription($customer, withLicensed: true);
        $headers = $this->apiHeaders();

        $grant = $this->grant($customer, 1000);
        $this->postJson("/v1/customers/{$customer->id}/balance_transactions", ['amount' => -300, 'currency' => 'usd'], $headers)->assertOk();
        $this->sendUsage($customer, 100);
        $this->sendUsage($customer, 50);

        $invoice = $this->renew($subscription);

        // licensed 2000 + 150 units x 10 = 1500; the grant takes 1000 of the usage (pre-tax), the balance 300 of the rest
        $this->assertSame([3500, 2500], [$invoice->subtotal, $invoice->total]);
        $this->assertSame([2200, 2200, 0], [$invoice->amount_due, $invoice->amount_remaining, $invoice->ending_balance]);
        $this->assertSame(-300, $invoice->starting_balance);

        $json = $this->getJson("/v1/invoices/{$invoice->id}", $headers)->assertOk()->json();
        $credit = $json['total_pretax_credit_amounts'];
        $this->assertCount(1, $credit);
        $this->assertSame([1000, 'credit_balance_transaction'], [$credit[0]['amount'], $credit[0]['type']]);

        $usage = collect($json['lines']['data'])->first(fn ($line) => str_contains($line['description'], 'usage'));
        $this->assertSame($credit, $usage['pretax_credit_amounts']);
        $licensed = collect($json['lines']['data'])->first(fn ($line) => ! str_contains($line['description'], 'usage'));
        $this->assertSame([], $licensed['pretax_credit_amounts']);

        $transaction = $this->getJson("/v1/billing/credit_balance_transactions/{$credit[0]['credit_balance_transaction']}", $headers)->assertOk()->json();
        $this->assertSame('credits_applied', $transaction['debit']['type']);
        $this->assertSame([$invoice->id, $usage['id'], $grant['id']], [$transaction['debit']['credits_applied']['invoice'], $transaction['debit']['credits_applied']['invoice_line_item'], $transaction['credit_grant']]);
        $this->assertSame(0, $this->summary($customer->id)[0]['available_balance']['monetary']['value']);
        $this->assertContains('billing.credit_balance_transaction.created', Event::query()->pluck('type')->all());
    }

    public function test_priority_then_earliest_expiry_decide_the_order_and_expired_grants_are_skipped(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->meteredSubscription($customer);

        $late = $this->grant($customer, 900, ['name' => 'no expiry']);
        $soon = $this->grant($customer, 600, ['name' => 'expires first', 'expires_at' => now()->addDays(35)->getTimestamp()]);
        $later = $this->grant($customer, 100, ['name' => 'expires second', 'expires_at' => now()->addDays(60)->getTimestamp()]);
        $first = $this->grant($customer, 400, ['name' => 'priority', 'priority' => 10]);
        $lapsing = $this->grant($customer, 500, ['priority' => 0, 'expires_at' => now()->addDays(10)->getTimestamp()]);
        $this->sendUsage($customer, 150); // 1500

        $invoice = $this->renew($subscription);

        // 1500 = 400 (priority 10) + 600 + 100 (expiry order among priority 50) + 400 of the open-ended grant
        $this->assertSame([1500, 0, 0], [$invoice->subtotal, $invoice->total, $invoice->amount_due]);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);

        $ledger = collect($this->getJson("/v1/billing/credit_balance_transactions?customer={$customer->id}&limit=100", $this->apiHeaders())->json('data'));
        $applied = $ledger->filter(fn ($t) => ($t['debit']['type'] ?? null) === 'credits_applied')->reverse()->values();
        $this->assertSame(
            [[$first['id'], 400], [$soon['id'], 600], [$later['id'], 100], [$late['id'], 400]],
            $applied->map(fn ($t) => [$t['credit_grant'], $t['debit']['amount']['monetary']['value']])->all(),
        );

        $this->assertSame(500, $this->summary($customer->id)[0]['available_balance']['monetary']['value']);
        // lapsed before the renewal: written off, never applied
        $written = $ledger->first(fn ($t) => $t['credit_grant'] === $lapsing['id'] && $t['type'] === 'debit');
        $this->assertSame(['credits_expired', 500], [$written['debit']['type'], $written['debit']['amount']['monetary']['value']]);
    }

    public function test_voiding_the_invoice_gives_the_credits_back(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->meteredSubscription($customer, withLicensed: true);
        $headers = $this->apiHeaders();

        $this->grant($customer, 1000);
        $this->sendUsage($customer, 80); // 800, fully covered
        $invoice = $this->renew($subscription);

        $this->assertSame([2000, 2000], [$invoice->total, $invoice->amount_due]);
        $this->assertSame(200, $this->summary($customer->id)[0]['available_balance']['monetary']['value']);

        $this->postJson("/v1/invoices/{$invoice->id}/void", [], $headers)->assertOk()->assertJsonPath('status', 'void');
        $this->postJson("/v1/invoices/{$invoice->id}/void", [], $headers)->assertOk();

        $this->assertSame(1000, $this->summary($customer->id)[0]['available_balance']['monetary']['value']);

        $reversal = collect($this->getJson("/v1/billing/credit_balance_transactions?customer={$customer->id}", $headers)->json('data'))
            ->where('type', 'credit')->where('credit.type', 'credits_application_invoice_voided');
        $this->assertCount(1, $reversal);
        $this->assertSame([800, $invoice->id], [$reversal->first()['credit']['amount']['monetary']['value'], $reversal->first()['credit']['credits_application_invoice_voided']['invoice']]);
    }

    public function test_all_scope_grants_cover_licensed_lines_and_can_settle_an_invoice(): void
    {
        $customer = $this->makeCustomer();
        $this->grant($customer, 5000, ['applicability_config' => ['scope' => ['price_type' => 'all']]]);
        $metered = $this->grant($customer, 700);

        $subscription = $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 2000]));
        $invoice = $subscription->latestInvoice;

        $this->assertSame([0, 0, InvoiceStatus::Paid], [$invoice->total, $invoice->amount_due, $invoice->status]);
        $this->assertSame(3700, $this->summary($customer->id)[0]['available_balance']['monetary']['value']);
        $this->assertSame(700, app(CreditGrantService::class)->remaining(CreditGrant::findOrFail($metered['id'])));
    }

    public function test_credits_apply_before_tax_and_bound_what_a_credit_note_can_give_back(): void
    {
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $rate = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 10, 'inclusive' => false], $headers)->assertOk()->json('id');
        $subscription = $this->meteredSubscription($customer, withLicensed: true, options: ['default_tax_rates' => [$rate]]);

        $this->grant($customer, 1000);
        $this->sendUsage($customer, 150); // 1500
        $invoice = $this->renew($subscription);

        // (2000 + 1500 - 1000 credit) + 10% tax on what the credit leaves
        $this->assertSame([3500, 250, 2750, 2500, 2750], [$invoice->subtotal, $invoice->tax, $invoice->total, $invoice->total_excluding_tax, $invoice->amount_due]);
        $usage = $invoice->lines()->get()->first(fn ($line) => $line->pretax_credit_amounts !== null);
        $this->assertSame([1000, 50, 550], [$usage->pretaxCreditAmount(), $usage->tax_amount, $usage->total()]);
        $hosted = $this->getJson("/v1/invoices/{$invoice->id}", $headers)->json('hosted_invoice_url');
        $this->get(parse_url($hosted, PHP_URL_PATH))->assertOk()->assertSee('Credits applied')->assertSee('10.00 USD');

        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['paid_out_of_band' => true], $headers)->assertOk();
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 2751, 'credit_amount' => 2751], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'credit_note_amount_exceeds_invoice');
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 2750, 'credit_amount' => 2750], $headers)->assertOk();
    }
}
