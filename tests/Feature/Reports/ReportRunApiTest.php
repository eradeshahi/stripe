<?php

namespace Tests\Feature\Reports;

use App\Billing\Jobs\GenerateReportRun;
use App\Billing\Services\ReportingService;
use App\Billing\Services\ReportRunService;
use App\Models\Event;
use App\Models\ReportRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class ReportRunApiTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('reports');
    }

    private function start(string $type, array $parameters = [], ?array $headers = null)
    {
        return $this->postJson('/v1/reporting/report_runs', ['report_type' => $type, 'parameters' => $parameters], $headers ?? $this->apiHeaders());
    }

    private function ts(string $date): int
    {
        return CarbonImmutable::parse($date, 'UTC')->getTimestamp();
    }

    /** @return array<string, mixed> */
    private function range(): array
    {
        return ['interval_start' => $this->ts('2026-01-01'), 'interval_end' => $this->ts('2026-03-01')];
    }

    public function test_a_report_run_is_queued_then_succeeds_with_a_signed_download(): void
    {
        $this->seedRevenue();
        Queue::fake();

        $created = $this->start('revenue.monthly', $this->range() + ['currency' => 'usd'])->assertOk()
            ->assertJsonPath('object', 'reporting.report_run')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('result', null)
            ->assertJsonPath('parameters.currency', 'usd');
        $id = $created->json('id');

        $this->assertStringStartsWith('frr_', $id);
        Queue::assertPushed(GenerateReportRun::class, fn (GenerateReportRun $job) => $job->reportRunId === $id);

        $stale = ReportRun::query()->findOrFail($id);
        app()->call([new GenerateReportRun($id), 'handle']);
        app()->call([new GenerateReportRun($id), 'handle']);
        app(ReportRunService::class)->fail($stale);

        $run = $this->getJson("/v1/reporting/report_runs/{$id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('result.object', 'file')
            ->assertJsonPath('result.type', 'csv')
            ->assertJsonPath('result.purpose', 'finance_report_run')
            ->assertJsonPath('succeeded_at', now()->getTimestamp())
            ->json();

        $this->assertSame(Storage::disk('reports')->size($this->billingAccount()->id.'/'.$id.'.csv'), $run['result']['size']);
        $this->assertSame(1, Event::query()->where('type', 'reporting.report_run.succeeded')->count());
        $this->assertSame(0, Event::query()->where('type', 'reporting.report_run.failed')->count());
        $this->getJson('/v1/reporting/report_runs', $this->apiHeaders())->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonCount(1, 'data');

        $csv = $this->get($run['result']['url'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->streamedContent();

        $this->assertSame([
            ['month' => '2026-01', 'currency' => 'usd', 'invoices_paid' => '2', 'gross' => '35.00', 'refunds' => '0.00', 'credit_notes' => '0.00', 'net' => '35.00'],
            ['month' => '2026-02', 'currency' => 'usd', 'invoices_paid' => '1', 'gross' => '40.00', 'refunds' => '5.00', 'credit_notes' => '3.00', 'net' => '32.00'],
        ], $this->csvRows($csv));
    }

    public function test_the_synchronous_queue_finishes_the_run_within_the_request(): void
    {
        $this->seedRevenue();

        $run = $this->start('mrr.monthly', ['interval_end' => $this->ts('2026-03-01'), 'columns' => ['month', 'currency', 'new', 'mrr']])->assertOk()
            ->assertJsonPath('status', 'succeeded')->json();

        $this->assertSame($this->ts('2026-03-01'), $run['parameters']['interval_end']);
        $this->assertSame($this->ts('2025-04-01'), $run['parameters']['interval_start']);
        $this->assertSame(['month', 'currency', 'new', 'mrr'], array_keys($this->csvRows($this->get($run['result']['url'])->streamedContent())[0]));
    }

    public function test_itemized_reports_list_records_in_the_interval_with_the_requested_columns(): void
    {
        $this->seedRevenue();
        $this->makeCustomer(['name' => '=HYPERLINK("http://evil")', 'email' => 'evil@example.com']);
        $this->inMode(false, fn () => $this->makeCustomer(['email' => 'rival@example.com']), $this->createAccount('Rival'));

        $get = fn (string $type, array $parameters = []) => $this->csvRows($this->get($this->start($type, $parameters)->assertJsonPath('status', 'succeeded')->json('result.url'))->streamedContent());

        $customers = collect($get('customers.itemized', ['columns' => ['customer', 'name', 'email']]))->keyBy('email');
        $this->assertCount(4, $customers);
        $this->assertSame('Ada Lovelace', $customers['ada@example.com']['name']);
        $this->assertSame('\'=HYPERLINK("http://evil")', $customers['evil@example.com']['name']);

        $invoices = collect($get('invoices.itemized', ['currency' => 'usd']))->keyBy('invoice');
        $this->assertCount(3, $invoices);
        $paid = $invoices->firstWhere('total', '40.00');
        $this->assertSame(['paid', 'ada@example.com', '40.00', '0.00', '2026-02-05T12:00:00Z'], [$paid['status'], $paid['customer_email'], $paid['amount_paid'], $paid['amount_remaining'], $paid['paid_at']]);
        $this->assertCount(2, $get('invoices.itemized', ['interval_start' => $this->ts('2026-01-15'), 'interval_end' => $this->ts('2026-02-28'), 'currency' => 'usd']));

        $subscriptions = $get('subscriptions.itemized', ['currency' => 'eur']);
        $this->assertCount(1, $subscriptions);
        $this->assertSame(['active', '7.00'], [$subscriptions[0]['status'], $subscriptions[0]['mrr']]);

        $payments = $get('payments.itemized');
        $this->assertCount(1, $payments);
        $this->assertSame(['succeeded', '40.00', '5.00'], [$payments[0]['status'], $payments[0]['amount'], $payments[0]['refunded']]);
        $this->get($this->start('invoices.itemized', ['columns' => ['invoice', 'number']])->json('result.url'))->assertOk();
    }

    public function test_a_failing_generator_marks_the_run_failed_and_emits_the_event(): void
    {
        $this->mock(ReportingService::class)->shouldReceive('revenueByMonth')->andThrow(new \RuntimeException('boom'));

        $run = $this->start('revenue.monthly')->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('result', null)->json();

        $this->assertStringNotContainsString('boom', $run['error']);
        $this->assertSame(1, Event::query()->where('type', 'reporting.report_run.failed')->where('object_id', $run['id'])->count());
        $this->assertSame(0, Event::query()->where('type', 'reporting.report_run.succeeded')->count());
        $this->get('/files/report_runs/'.$run['id'], $this->apiHeaders())->assertNotFound();
    }

    public function test_download_needs_the_accounts_key_or_a_valid_signed_link(): void
    {
        $this->seedRevenue();
        $run = $this->start('revenue.monthly', $this->range())->json();
        $path = '/files/report_runs/'.$run['id'];
        $rival = $this->createAccount('Rival');

        $this->get($path, $this->apiHeaders())->assertOk();
        $this->get($path, $this->restrictedHeaders(['report_runs' => 'read']))->assertOk();
        $this->get($path)->assertUnauthorized();
        $this->get($path, ['Authorization' => 'Bearer sk_test_nonsense'])->assertUnauthorized();
        $this->get($path, $this->apiHeaders(account: $rival))->assertNotFound();
        $this->get('/files/report_runs/frr_'.str_repeat('0', 26), $this->apiHeaders(account: $rival))->assertNotFound();
        $this->get('/files/report_runs/frr_'.str_repeat('0', 26))->assertUnauthorized();
        $this->get($path, $this->restrictedHeaders(['customers' => 'read']))->assertForbidden();
        $this->get($path.'?signature=forged')->assertForbidden()->assertJsonPath('error.code', 'invalid_signature');
        $this->get($path, $this->apiHeaders())->assertHeader('Cache-Control', 'no-store, private');

        $url = $run['result']['url'];
        $this->get($url)->assertOk();
        $this->get(str_replace($run['id'], 'frr_'.str_repeat('0', 26), $url))->assertForbidden();

        $headers = $this->apiHeaders();
        $this->billingAccount()->update(['suspended_at' => now()]);
        $this->get($path, $headers)->assertForbidden()->assertJsonPath('error.code', 'account_suspended');
        $this->billingAccount()->update(['suspended_at' => null]);

        $this->travel(59)->minutes();
        $this->get($url)->assertOk();
        $this->travel(2)->minutes();
        $this->get($url)->assertForbidden()->assertJsonPath('error.code', 'invalid_signature');
        $this->getJson("/v1/reporting/report_runs/{$run['id']}", $this->apiHeaders())->assertJsonPath('status', 'succeeded');
        $this->get($this->getJson("/v1/reporting/report_runs/{$run['id']}", $this->apiHeaders())->json('result.url'))->assertOk();
    }

    public function test_the_event_carries_a_plain_url_that_needs_a_key_with_report_runs_access(): void
    {
        $this->seedRevenue();
        $id = $this->start('revenue.monthly', $this->range())->assertJsonPath('status', 'succeeded')->json('id');
        $eventsOnly = $this->restrictedHeaders(['events' => 'read']);

        $result = $this->getJson('/v1/events?type=reporting.report_run.succeeded', $eventsOnly)->assertOk()->json('data.0.data.object.result');

        $this->assertSame([url('/files/report_runs/'.$id), null], [$result['url'], $result['expires_at']]);
        $this->get($result['url'])->assertUnauthorized();
        $this->get($result['url'], $eventsOnly)->assertForbidden();
        $this->get($result['url'], $this->apiHeaders())->assertOk();
    }

    public function test_runs_are_private_to_their_account_and_mode_and_validated(): void
    {
        $this->seedRevenue();
        $mine = $this->start('revenue.monthly', $this->range())->json('id');
        $rival = $this->createAccount('Rival');
        $theirs = $this->start('customers.itemized', headers: $this->apiHeaders(account: $rival))->json('id');
        $live = $this->start('customers.itemized', headers: $this->apiHeaders(true))->json('id');

        $this->getJson("/v1/reporting/report_runs/{$theirs}", $this->apiHeaders())->assertNotFound();
        $this->getJson("/v1/reporting/report_runs/{$live}", $this->apiHeaders())->assertNotFound();
        $this->getJson('/v1/reporting/report_runs', $this->apiHeaders())->assertJsonPath('data.0.id', $mine)->assertJsonCount(1, 'data');
        $this->getJson('/v1/reporting/report_runs', $this->restrictedHeaders(['customers' => 'read']))->assertForbidden();
        $this->getJson('/v1/reporting/report_runs', $this->restrictedHeaders(['report_runs' => 'read']))->assertOk();
        $this->start('customers.itemized', headers: $this->restrictedHeaders(['report_runs' => 'read']))->assertForbidden();

        $this->start('balance.summary')->assertStatus(400)->assertJsonPath('error.param', 'report_type');
        $this->postJson('/v1/reporting/report_runs', [], $this->apiHeaders())->assertStatus(400);
        $this->start('revenue.monthly', ['interval_start' => 20, 'interval_end' => 10])->assertStatus(400)->assertJsonPath('error.param', 'parameters[interval_end]');
        $this->start('revenue.monthly', ['bogus' => 1])->assertStatus(400)->assertJsonPath('error.param', 'parameters[bogus]');
        $this->start('revenue.monthly', ['columns' => ['month', 'nope']])->assertStatus(400);
        $this->start('revenue.monthly', ['currency' => 'dollars'])->assertStatus(400);
        $this->assertSame(2, ReportRun::withoutGlobalScopes()->where('account_id', $this->billingAccount()->id)->count());
    }
}
