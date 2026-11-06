<?php

namespace Tests\Feature\Credits;

use App\Billing\Services\CreditGrantService;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Models\CreditBalanceTransaction;
use App\Models\CreditGrant;
use App\Models\CreditNote;
use Tests\TestCase;

class CreditPreviewTest extends TestCase
{
    use MeteredSetup;

    private function available(string $customerId): int
    {
        return $this->getJson('/v1/billing/credit_balance_summary?currency=usd&customer='.$customerId, $this->apiHeaders())->json('balances.0.available_balance.monetary.value');
    }

    /** @return array<string, array{int, int}> per line: [amount, credit] keyed by "usage" or "licensed" */
    private function byLine(array $invoice): array
    {
        $lines = [];

        foreach ($invoice['lines']['data'] as $line) {
            $lines[str_contains($line['description'], 'usage') ? 'usage' : 'licensed'] = [$line['amount'], array_sum(array_column($line['pretax_credit_amounts'], 'amount'))];
        }

        return $lines;
    }

    /** Renewal invoice of a 10% VAT subscription: licensed 2000 (tax 200) and 150 units of usage = 1500, of which 1000 is paid by a grant (net 500, tax 50). */
    private function creditedInvoice(): array
    {
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $rate = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 10, 'inclusive' => false], $headers)->assertOk()->json('id');
        $subscription = $this->meteredSubscription($customer, withLicensed: true, options: ['default_tax_rates' => [$rate]]);
        $grant = $this->grant($customer, 1000);
        $this->sendUsage($customer, 150);
        $invoice = $this->renew($subscription);

        $json = $this->getJson("/v1/invoices/{$invoice->id}", $headers)->assertOk()->json();
        $this->assertSame([2750, 2750], [$json['total'], $json['amount_due']]);

        return [$customer, $json, collect($json['lines']['data'])->first(fn ($l) => str_contains($l['description'], 'usage')), $grant];
    }

    public function test_upcoming_preview_applies_grants_like_finalization_without_consuming_them(): void
    {
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $rate = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 10, 'inclusive' => false], $headers)->assertOk()->json('id');
        $subscription = $this->meteredSubscription($customer, withLicensed: true, options: ['default_tax_rates' => [$rate]]);

        $this->grant($customer, 400, ['priority' => 10]);
        $this->grant($customer, 5000, ['applicability_config' => ['scope' => ['price_type' => 'all']], 'expires_at' => now()->addDays(3)->getTimestamp()]); // lapses before the renewal
        $this->grant($customer, 700, ['applicability_config' => ['scope' => ['price_type' => 'all']]]);
        $this->grant($customer, 900, ['amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'eur', 'value' => 900]]]);
        $this->sendUsage($customer, 150); // 1500

        $preview = $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $headers)->assertOk()->json();

        // 400 (priority 10) then the 700 all-scope grant fill the usage line (listed first); the 5000 and the eur grant are out
        // (2000 + 1500 - 1100 = 2400, plus 10% on licensed 2000 and usage 400)
        $this->assertSame([3500, 2400, 2640, 2640], [$preview['subtotal'], $preview['total_excluding_tax'], $preview['total'], $preview['amount_due']]);
        $this->assertSame([400, 700], array_column($preview['total_pretax_credit_amounts'], 'amount'));
        $this->assertSame(['usage' => [1500, 1100], 'licensed' => [2000, 0]], $this->byLine($preview));

        $this->assertSame(6100, $this->available($customer->id));
        $this->assertSame(0, CreditBalanceTransaction::query()->where('kind', 'applied')->count());
        $dashboard = app(SubscriptionOperator::class)->upcoming($subscription);
        $this->assertSame([1100, 2640], [$dashboard['credits'], $dashboard['total']]);

        $invoice = $this->renew($subscription);
        $final = $this->getJson("/v1/invoices/{$invoice->id}", $headers)->assertOk()->json();

        foreach (['subtotal', 'total_excluding_tax', 'total', 'amount_due'] as $field) {
            $this->assertSame($preview[$field], $final[$field], $field);
        }

        $this->assertSame(array_column($preview['total_pretax_credit_amounts'], 'amount'), array_column($final['total_pretax_credit_amounts'], 'amount'));
        $this->assertSame($this->byLine($preview), $this->byLine($final));
    }

    public function test_create_preview_for_a_new_subscription_shows_the_credit_and_leaves_the_grant_alone(): void
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['unit_amount' => 2000]);
        $this->grant($customer, 500, ['applicability_config' => ['scope' => ['price_type' => 'all']]]);

        $preview = $this->postJson('/v1/invoices/create_preview', [
            'customer' => $customer->id, 'subscription_details' => ['items' => [['price' => $price->id, 'quantity' => 1]]],
        ], $this->apiHeaders())->assertOk()->json();

        $this->assertSame([2000, 1500, 1500], [$preview['subtotal'], $preview['total'], $preview['amount_due']]);
        $this->assertSame([500], array_column($preview['total_pretax_credit_amounts'], 'amount'));
        $this->assertSame(500, $preview['lines']['data'][0]['pretax_credit_amounts'][0]['amount']);
        $this->assertSame(500, app(CreditGrantService::class)->remaining(CreditGrant::query()->sole()));

        $subscription = $this->makeSubscription($customer, $price);
        $this->assertSame([1500, 1500], [$subscription->latestInvoice->total, $subscription->latestInvoice->amount_due]);
    }

    public function test_credit_note_lines_carry_their_share_of_the_credit_and_give_it_back_to_the_grant(): void
    {
        [$customer, $invoice, $usage, $grant] = $this->creditedInvoice();
        $headers = $this->apiHeaders();
        $this->assertSame(0, $this->available($customer->id));

        // half of the usage line: amount 750, credit 500, tax 25 (half of 50) = 275
        $first = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $usage['id'], 'quantity' => 75]],
        ], $headers)->assertOk()->json();

        $this->assertSame([750, 0, 25, 275], [$first['subtotal'], $first['discount_amount'], $first['total_taxes'][0]['amount'], $first['total']]);
        $this->assertSame([500], array_column($first['pretax_credit_amounts'], 'amount'));
        $this->assertSame(500, $first['lines']['data'][0]['pretax_credit_amounts'][0]['amount']);
        $this->assertSame(500, $this->available($customer->id));
        $this->assertSame(2475, $this->getJson("/v1/invoices/{$invoice['id']}", $headers)->json('amount_due'));

        // the closing part takes the rest: 750, credit 500, tax 25
        $second = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $usage['id'], 'quantity' => 75]],
        ], $headers)->assertOk()->json();

        $this->assertSame([750, 25, 275], [$second['subtotal'], $second['total_taxes'][0]['amount'], $second['total']]);
        $this->assertSame(1000, $this->available($customer->id));
        $this->assertSame(1000, app(CreditGrantService::class)->remaining(CreditGrant::findOrFail($grant['id'])));

        $ledger = collect($this->getJson("/v1/billing/credit_balance_transactions?customer={$customer->id}&limit=100", $headers)->json('data'));
        $restored = $ledger->filter(fn ($t) => ($t['credit']['type'] ?? null) === 'credits_application_credit_note');
        $this->assertSame([500, 500], $restored->map(fn ($t) => $t['credit']['amount']['monetary']['value'])->values()->all());
        $this->assertSame($second['id'], $restored->first()['credit']['credits_application_credit_note']['credit_note']);

        // voiding the second note takes its 500 back out of the grant
        $this->postJson("/v1/credit_notes/{$second['id']}/void", [], $headers)->assertOk();
        $this->assertSame(500, $this->available($customer->id));
    }

    public function test_voiding_an_invoice_does_not_give_back_credit_a_credit_note_already_restored(): void
    {
        [$customer, $invoice, $usage] = $this->creditedInvoice();
        $headers = $this->apiHeaders();

        $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $usage['id'], 'quantity' => 75]],
        ], $headers)->assertOk();
        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $headers)->assertOk();

        $this->assertSame(1000, $this->available($customer->id));
    }

    public function test_flat_credit_notes_carry_a_proportional_credit_share_and_give_it_back(): void
    {
        [$customer, $invoice, $usage, $grant] = $this->creditedInvoice(); // total 2750 after 1000 of credit
        $headers = $this->apiHeaders();
        $grantModel = CreditGrant::findOrFail($grant['id']);

        // half of what is left (1375 of 2750): half of the 1000 credit, so the line is 1375 + 500 gross
        $first = $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 1375], $headers)->assertOk()->json();

        $this->assertSame([1875, 1375], [$first['subtotal'], $first['total']]);
        $this->assertSame([500], array_column($first['pretax_credit_amounts'], 'amount'));
        $this->assertSame(500, $this->available($customer->id));

        // a line note closing the usage line only gets the credit the flat note left (500), never the whole 1000
        $second = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $usage['id'], 'quantity' => 150]],
        ], $headers)->assertOk()->json();

        $this->assertSame([500], array_column($second['pretax_credit_amounts'], 'amount')); // 1500 - 500 + tax 50 = 1050
        $this->assertSame(1050, $second['total']);
        $this->assertSame(1000, app(CreditGrantService::class)->remaining($grantModel));

        // what is left to credit (2750 - 1375 - 1050 = 325) takes no credit: nothing is left on the applications
        $third = $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 325], $headers)->assertOk()->json();
        $this->assertSame([325, 325], [$third['subtotal'], $third['total']]);
        $this->assertSame(1000, app(CreditGrantService::class)->remaining($grantModel));
    }

    public function test_voiding_a_credit_note_takes_back_only_what_the_grant_still_holds(): void
    {
        [$customer, $invoice, , $grant] = $this->creditedInvoice();
        $headers = $this->apiHeaders();
        $service = app(CreditGrantService::class);
        $grantModel = CreditGrant::findOrFail($grant['id']);

        $note = $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 1375], $headers)->assertOk()->json();
        $this->assertSame(500, $service->remaining($grantModel));

        // the customer spends 300 of the restored credit elsewhere
        CreditBalanceTransaction::create([
            'customer_id' => $customer->id, 'credit_grant_id' => $grantModel->id, 'type' => 'debit', 'kind' => 'applied',
            'amount' => 300, 'currency' => 'usd', 'effective_at' => now(),
        ]);

        $this->postJson("/v1/credit_notes/{$note['id']}/void", [], $headers)->assertOk();
        $this->assertSame(0, $service->remaining($grantModel)); // 200 taken back, not 500: never negative

        // a later note crediting everything left gives back 1000 - 300 still restored = 700, never the whole 1000 again
        $preview = $this->getJson("/v1/credit_notes/preview?invoice={$invoice['id']}&amount=2750", $headers)->assertOk()->json();
        $this->assertSame([700], array_column($preview['pretax_credit_amounts'], 'amount'));

        // voiding the invoice gives back only what is neither restored nor spent: 1000 - (500 - 200) = 700
        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $headers)->assertOk();
        $this->assertSame(700, $service->remaining($grantModel));
    }

    public function test_credit_note_pdf_shows_the_credits_applied(): void
    {
        [, $invoice, $usage] = $this->creditedInvoice();
        $note = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $usage['id'], 'quantity' => 75]],
        ], $this->apiHeaders())->assertOk()->json();

        $model = CreditNote::query()->with(['lines', 'invoice', 'customer'])->findOrFail($note['id']);
        $html = view('hosted.pdf-credit-note', ['note' => $model, 'invoice' => $model->invoice, 'account' => $this->billingAccount(), 'rates' => collect()])->render();

        $this->assertStringContainsString('Credits applied', $html);
        $this->assertStringContainsString('-5.00 USD', $html);
    }
}
