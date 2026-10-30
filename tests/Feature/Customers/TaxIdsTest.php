<?php

namespace Tests\Feature\Customers;

use App\Billing\Services\InvoiceService;
use App\Models\Event;
use App\Models\Invoice;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class TaxIdsTest extends TestCase
{
    public function test_create_retrieve_list_and_delete_with_events(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();

        $id = $this->postJson("/v1/customers/{$customer->id}/tax_ids", ['type' => 'gb_vat', 'value' => 'GB123456789'], $headers)
            ->assertOk()
            ->assertJsonPath('object', 'tax_id')
            ->assertJsonPath('country', 'GB')
            ->assertJsonPath('customer', $customer->id)
            ->assertJsonPath('verification.status', 'unavailable')
            ->json('id');

        $this->assertStringStartsWith('txi_', $id);
        $this->postJson("/v1/customers/{$customer->id}/tax_ids", ['type' => 'eu_vat', 'value' => 'DE1'], $headers)->assertJsonPath('country', null);

        $this->getJson("/v1/customers/{$customer->id}/tax_ids/{$id}", $headers)->assertOk()->assertJsonPath('value', 'GB123456789');
        $this->getJson("/v1/customers/{$customer->id}/tax_ids", $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/v1/customers/{$customer->id}?expand[]=tax_ids", $headers)->assertOk()
            ->assertJsonPath('tax_ids.object', 'list')
            ->assertJsonCount(2, 'tax_ids.data');
        $this->getJson("/v1/customers/{$customer->id}", $headers)->assertOk()->assertJsonMissingPath('tax_ids');

        $this->deleteJson("/v1/customers/{$customer->id}/tax_ids/{$id}", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson("/v1/customers/{$customer->id}/tax_ids/{$id}", $headers)->assertNotFound();

        $this->assertSame(1, Event::where('type', 'customer.tax_id.created')->where('object_id', $id)->count());
        $this->assertSame(1, Event::where('type', 'customer.tax_id.deleted')->where('object_id', $id)->count());
    }

    public function test_validation_and_limit(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $url = "/v1/customers/{$customer->id}/tax_ids";

        $this->postJson($url, ['type' => 'BAD-1', 'value' => 'x'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'type');
        $this->postJson($url, ['type' => 'us_ein'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'value');
        $this->postJson($url, ['type' => 'us_ein', 'value' => 'x', 'bogus' => 1], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        foreach (range(1, 5) as $n) {
            $this->postJson($url, ['type' => 'us_ein', 'value' => "12-{$n}"], $headers)->assertOk();
        }

        $this->postJson($url, ['type' => 'us_ein', 'value' => '12-6'], $headers)->assertStatus(400);
    }

    public function test_tenant_isolation_and_deleted_customers_are_read_only(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $id = $this->postJson("/v1/customers/{$customer->id}/tax_ids", ['type' => 'in_gst', 'value' => '29ABC'], $headers)->json('id');

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/customers/{$customer->id}/tax_ids/{$id}", $this->apiHeaders(account: $other))->assertNotFound();
        $this->getJson("/v1/customers/{$customer->id}/tax_ids", $this->apiHeaders(account: $other))->assertNotFound();

        $this->deleteJson("/v1/customers/{$customer->id}", [], $headers)->assertOk();
        $this->getJson("/v1/customers/{$customer->id}/tax_ids/{$id}", $headers)->assertOk();
        $this->postJson("/v1/customers/{$customer->id}/tax_ids", ['type' => 'us_ein', 'value' => '1'], $headers)->assertNotFound();
        $this->deleteJson("/v1/customers/{$customer->id}/tax_ids/{$id}", [], $headers)->assertNotFound();
    }

    public function test_tax_ids_are_printed_in_the_pdf_header(): void
    {
        $customer = $this->makeCustomer();
        $customer->taxIds()->create(['type' => 'eu_vat', 'value' => 'DE999888777']);
        $invoice = Invoice::query()->findOrFail(app(InvoiceService::class)->createDraft($customer, ['currency' => 'usd'])->id);

        $html = View::make('hosted.pdf-invoice', [
            'invoice' => $invoice->load(['lines', 'customer']),
            'account' => $this->billingAccount(),
            'notes' => collect(),
            'rates' => collect(),
            'testMode' => true,
        ])->render();

        $this->assertStringContainsString('EU VAT: DE999888777', $html);
    }
}
