<?php

namespace Tests\Feature\Concurrency;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Services\CreditGrantService;
use App\Billing\Services\InvoiceItemService;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\PaymentLinkService;
use App\Billing\Services\PaymentService;
use App\Billing\Services\PlatformAccounts;
use App\Billing\Services\SubscriptionService;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\CheckoutSession;
use App\Models\CreditBalanceTransaction;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Row locks and unique indexes under real concurrency: several PHP processes hit one MySQL database at the same
 * moment (RunsRaces) and the committed rows are checked for their invariants. Skipped on SQLite, which serializes
 * writers; the MySQL CI job runs it. Uses its own database, never the one RefreshDatabase wipes.
 */
class ConcurrencyTest extends TestCase
{
    use RunsRaces;

    private const DATABASE = 'billing_conc_run';

    private const CALLBACK_SECRET = 'whsec_concurrency';

    private static bool $migrated = false;

    private string $run;

    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if ($app['config']['database.default'] !== 'mysql') {
            $this->markTestSkipped('Concurrency tests need real row locks: run them with phpunit.mysql.xml.');
        }

        $connection = $app['config']['database.connections.mysql'];
        $pdo = new PDO("mysql:host={$connection['host']};port={$connection['port']}", $connection['username'], $connection['password']);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS '.self::DATABASE.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $app['config']->set('database.connections.mysql.database', self::DATABASE);
        $app['db']->purge('mysql');

        if (! self::$migrated) {
            $app->make(Kernel::class)->call('migrate', ['--force' => true]);
            $this->clearLeftovers($app);
            self::$migrated = true;
        }

        return $app;
    }

    /** Rows must be committed for other processes to see them, so there is no wrapping transaction. */
    public function refreshTestDatabase(): void {}

    public static function tearDownAfterClass(): void
    {
        self::stopPool();
        parent::tearDownAfterClass();
    }

    /** Earlier runs leave committed rows behind, and billing:advance walks every account. DELETE, not TRUNCATE: DDL is slow. */
    private function clearLeftovers(Application $app): void
    {
        $db = $app['db']->connection();
        $db->statement('SET FOREIGN_KEY_CHECKS=0');

        foreach ($db->select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', [self::DATABASE, 'BASE TABLE']) as $table) {
            $table->name === 'migrations' || $db->table($table->name)->delete();
        }

        $db->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->run = bin2hex(random_bytes(3));
        config(['billing.payments.providers.fake.webhook_secret' => self::CALLBACK_SECRET]);
    }

    private function key(?Account $account = null): string
    {
        return substr($this->apiHeaders(false, $account)['Authorization'], 7);
    }

    /** A draft invoice of one item, created through the services (the races exercise the API, not the setup). */
    private function draftInvoice(Account $account, string $customer, int $amount): string
    {
        return $this->inMode(false, function () use ($customer, $amount): string {
            $customer = Customer::query()->findOrFail($customer);
            app(InvoiceItemService::class)->create($customer, ['amount' => $amount, 'currency' => 'usd', 'description' => 'Setup']);

            return app(InvoiceService::class)->createDraft($customer, ['collection_method' => 'send_invoice', 'days_until_due' => 7, 'pending_invoice_items_behavior' => 'include'])->id;
        }, $account);
    }

    private function openInvoice(Account $account, string $customer, int $amount): string
    {
        $id = $this->draftInvoice($account, $customer, $amount);
        $this->inMode(false, fn () => app(InvoiceService::class)->finalize(Invoice::query()->findOrFail($id)), $account);

        return $id;
    }

    private function newCustomer(Account $account, string $email = 'jenny@example.com'): string
    {
        return $this->inMode(false, fn () => $this->makeCustomer(['email' => $email]), $account)->id;
    }

    /** @return list<array<string, mixed>> */
    private function http(Account $account, string $uri, array $body = [], ?string $idempotency = null, int $times = 1): array
    {
        return array_fill(0, $times, ['op' => 'http', 'method' => 'POST', 'uri' => $uri, 'body' => $body, 'key' => $this->key($account), 'idempotency' => $idempotency]);
    }

    private function user(string $email, array $attributes = []): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => 'a-long-test-password'] + $attributes);
    }

    private function eventCount(string $type, string $objectId): int
    {
        return Event::withoutGlobalScopes()->where('type', $type)->where('object_id', $objectId)->count();
    }

    public function test_two_owners_cannot_demote_or_remove_each_other_into_an_ownerless_account(): void
    {
        $rounds = [];

        $results = $this->race(4, 3, function (int $round) use (&$rounds): array {
            $account = $this->createAccount("Team {$round}");
            $a = $this->user("a{$round}.{$this->run}@team.test", ['account_id' => $account->id, 'role' => UserRole::Owner]);
            $b = $this->user("b{$round}.{$this->run}@team.test", ['account_id' => $account->id, 'role' => UserRole::Owner]);
            $rounds[$round] = $account;
            $op = fn (User $actor, User $target, string $action) => ['op' => 'team', 'account' => $account->id, 'actor' => $actor->id, 'target' => $target->id, 'action' => $action, 'role' => 'viewer'];

            return [$op($a, $b, 'role'), $op($b, $a, 'role'), $op($a, $b, 'remove'), $op($b, $a, 'remove')];
        });

        foreach ($results as $round => $outcomes) {
            $account = $rounds[$round];
            $owners = PlatformAccounts::owners($account);
            $successes = collect($outcomes)->where('ok', true)->count();
            $failures = collect($outcomes)->where('ok', false);

            $this->assertCount(1, $owners, "round {$round}: exactly one owner must remain");
            $this->assertSame(['Illuminate\Validation\ValidationException'], $failures->pluck('exception')->unique()->values()->all(), "round {$round}: losers are refused, not crashed");
            $this->assertSame($successes, AuditLog::withoutGlobalScopes()->where('account_id', $account->id)->where('action', 'like', 'team_member.%')->count());
        }
    }

    public function test_concurrent_platform_decisions_leave_a_consistent_state_and_matching_audit_rows(): void
    {
        $accounts = [];
        $admin = $this->user("ops.{$this->run}@platform.test");
        $admin->forceFill(['is_platform_admin' => true])->save();

        $results = $this->race(6, 3, function (int $round) use (&$accounts, $admin): array {
            $accounts[$round] = $account = $this->createAccount("Platform {$round}");
            $account->forceFill(['live_enabled' => $round % 2 === 1, 'live_requested_at' => now()])->save();
            $op = fn (string $method) => ['op' => 'platform', 'admin' => $admin->id, 'account' => $account->id, 'method' => $method];

            return [$op('approveLive'), $op('approveLive'), $op('revokeLive'), $op('suspend'), $op('suspend'), $op('unsuspend')];
        });

        foreach ($results as $round => $outcomes) {
            $account = $accounts[$round]->refresh();
            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: no call may crash");

            $applied = collect($outcomes)->where('applied', true)->count();
            $audit = AuditLog::withoutGlobalScopes()->where('account_id', $account->id)->where('object_id', $account->id)->orderBy('id')->get();
            $this->assertCount($applied, $audit, "round {$round}: one audit row per applied change");

            // Each flag only ever alternates, starting from its initial value, and the account ends where its last audit row says.
            foreach ([
                'live' => [['platform.live_access_approved', 'platform.live_access_revoked'], $round % 2 === 1, $account->live_enabled],
                'suspension' => [['platform.account_suspended', 'platform.account_unsuspended'], false, $account->suspended_at !== null],
            ] as $name => [[$on, $off], $initial, $final]) {
                $state = $initial;

                foreach ($audit->whereIn('action', [$on, $off]) as $row) {
                    $this->assertSame($state, $row->action === $off, "round {$round}: {$name} transition {$row->action} must start from the previous state");
                    $state = $row->action === $on;
                }

                $this->assertSame($state, $final, "round {$round}: {$name} final state");
            }
        }
    }

    public function test_the_same_payment_report_arriving_twice_is_applied_once(): void
    {
        $account = $this->billingAccount();
        $customer = $this->newCustomer($account);
        $invoices = [];

        $results = $this->race(4, 3, function (int $round) use ($account, $customer, &$invoices): array {
            $invoices[$round] = $id = $this->openInvoice($account, $customer, 1200);

            return array_merge(
                $this->http($account, "/v1/invoices/{$id}/pay", ['payment_reference' => "gw_{$round}_a"], times: 2),
                $this->http($account, "/v1/invoices/{$id}/pay", ['payment_reference' => "gw_{$round}_b"], times: 2),
            );
        });

        foreach ($results as $round => $outcomes) {
            $id = $invoices[$round];
            $statuses = collect($outcomes)->pluck('status');
            $payments = InvoicePayment::withoutGlobalScopes()->where('invoice_id', $id)->get();
            $invoice = Invoice::withoutGlobalScopes()->find($id);

            $this->assertCount(1, $payments, "round {$round}: exactly one payment applied");
            $this->assertSame(1200, $payments->sole()->amount);
            $this->assertSame(['paid', 0, 1200], [$invoice->status->value, $invoice->amount_remaining, $invoice->amount_paid]);
            $this->assertSame(1, $this->eventCount('invoice.paid', $id));
            $this->assertSame(1, $this->eventCount('invoice.payment_succeeded', $id));
            $this->assertTrue($statuses->every(fn ($status) => $status === 200 || $status === 400), "round {$round}: a late report is refused, not crashed");
        }
    }

    public function test_provider_callbacks_racing_a_merchant_report_pay_the_invoice_once(): void
    {
        $account = $this->billingAccount();
        $customer = $this->newCustomer($account);
        $invoices = [];

        $results = $this->race(4, 3, function (int $round) use ($account, $customer, &$invoices): array {
            $invoices[$round] = $id = $this->openInvoice($account, $customer, 2500);
            $payment = $this->inMode(false, fn () => app(PaymentService::class)->start(Invoice::query()->findOrFail($id), 'fake'))->id;
            $callback = fn (string $callbackId) => ['op' => 'callback', 'secret' => self::CALLBACK_SECRET, 'body' => [
                'callback_id' => "{$callbackId}_{$this->run}_{$round}", 'payment_id' => $payment, 'status' => 'succeeded', 'amount' => 2500, 'currency' => 'usd',
            ]];

            return [$callback('cb_a'), $callback('cb_a'), $callback('cb_b'), ...$this->http($account, "/v1/invoices/{$id}/pay", ['payment_reference' => "gw_cb_{$round}"])];
        });

        foreach ($results as $round => $outcomes) {
            $id = $invoices[$round];

            $this->assertNotContains(500, collect($outcomes)->pluck('status')->all(), "round {$round}: no crash");
            $this->assertSame([], collect($outcomes)->where('ok', false)->all());
            $this->assertCount(1, InvoicePayment::withoutGlobalScopes()->where('invoice_id', $id)->get(), "round {$round}: exactly one payment applied");
            $this->assertSame(1, $this->eventCount('invoice.paid', $id));
            $this->assertSame('paid', Invoice::withoutGlobalScopes()->find($id)->status->value);
        }
    }

    public function test_a_payment_report_racing_the_renewal_engine_neither_double_pays_nor_double_advances(): void
    {
        $account = $this->billingAccount();
        $customer = $this->makeCustomer(['email' => "renew.{$this->run}@example.com"]);
        $subscriptions = [];

        $results = $this->race(4, 2, function (int $round) use ($account, $customer, &$subscriptions): array {
            $subscription = $this->makeSubscription($customer);
            $first = $subscription->latest_invoice_id;
            $due = now()->subMinute()->startOfSecond();
            Subscription::query()->whereKey($subscription->id)->update([
                'billing_cycle_anchor' => $due->copy()->subMonth(), 'current_period_start' => $due->copy()->subMonth(), 'current_period_end' => $due,
            ]);
            $subscriptions[$round] = [$subscription->id, $first, $due];

            return array_merge(
                $this->http($account, "/v1/invoices/{$first}/pay", ['payment_reference' => "gw_renew_{$round}"], times: 2),
                [['op' => 'advance'], ['op' => 'advance']],
            );
        });

        foreach ($results as $round => $outcomes) {
            [$id, $first, $due] = $subscriptions[$round];
            $subscription = Subscription::query()->findOrFail($id);
            $renewals = Invoice::query()->where('subscription_id', $id)->where('billing_reason', 'subscription_cycle')->get();

            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: nothing crashed");
            $this->assertSame(0, collect($outcomes)->pluck('exit')->filter()->sum(), "round {$round}: billing:advance exits cleanly");
            $this->assertSame(1, InvoicePayment::query()->where('invoice_id', $first)->count(), "round {$round}: exactly one payment applied");
            $this->assertSame(1, $this->eventCount('invoice.paid', $first));
            $this->assertCount(1, $renewals, "round {$round}: exactly one renewal invoice");
            $this->assertSame($due->getTimestamp(), $subscription->current_period_start->getTimestamp(), "round {$round}: the period advanced exactly once");
            $this->assertSame(1, Event::query()->where('type', 'invoice.created')->where('object_id', $renewals->sole()->id)->count());
        }
    }

    public function test_the_same_idempotency_key_sent_concurrently_creates_one_object(): void
    {
        $account = $this->billingAccount();

        $results = $this->race(5, 3, fn (int $round) => $this->http($account, '/v1/customers', ['email' => "idem{$round}.{$this->run}@example.com", 'name' => 'Once'], "idem-key-{$this->run}-{$round}", 5));

        foreach ($results as $round => $outcomes) {
            $ok = collect($outcomes)->where('status', 200);
            $others = collect($outcomes)->where('status', '!=', 200);

            $this->assertCount(1, Customer::query()->where('email', "idem{$round}.{$this->run}@example.com")->get(), "round {$round}: one customer");
            $this->assertGreaterThanOrEqual(1, $ok->count());
            $this->assertCount(1, $ok->pluck('body.id')->unique(), "round {$round}: every success carries the same object");
            $this->assertTrue(
                $others->every(fn ($other) => $other['status'] === 409 && $other['body']['error']['code'] === 'idempotency_key_in_use'),
                "round {$round}: a loser gets the replay or a 409, nothing else",
            );
        }
    }

    public function test_invoice_numbers_stay_gap_free_and_unique_under_concurrent_finalization(): void
    {
        $accounts = [];

        $results = $this->race(6, 2, function (int $round) use (&$accounts): array {
            $accounts[$round] = $account = $this->createAccount("Numbers {$round}");
            $ids = [];

            foreach (range(1, 6) as $n) {
                $ids[] = $this->draftInvoice($account, $this->newCustomer($account, "c{$n}@numbers{$round}.{$this->run}.test"), 1000 + $n);
            }

            return array_map(fn (string $id) => $this->http($account, "/v1/invoices/{$id}/finalize")[0], $ids);
        });

        foreach ($results as $round => $outcomes) {
            $numbers = Invoice::withoutGlobalScopes()->where('account_id', $accounts[$round]->id)->whereNotNull('number')->orderBy('number')->pluck('number')->all();

            $this->assertSame([], collect($outcomes)->where('status', '!=', 200)->all(), "round {$round}: every finalization succeeds");
            $this->assertCount(6, $numbers);
            $this->assertSame(range(1, 6), array_map(fn ($number) => (int) substr($number, strrpos($number, '-') + 1), $numbers), "round {$round}: 1..6 with no gap or duplicate");
            $this->assertSame(6, (int) DB::table('sequences')->where('account_id', $accounts[$round]->id)->where('name', 'invoice')->value('value'));
        }
    }

    public function test_credit_grants_consumed_by_two_invoices_at_once_are_never_overspent(): void
    {
        $account = $this->billingAccount();
        $grants = [];

        $results = $this->race(3, 3, function (int $round) use ($account, &$grants): array {
            $customer = $this->newCustomer($account, "credits{$round}.{$this->run}@example.com");
            $grants[$round] = $this->inMode(false, fn () => app(CreditGrantService::class)->create(Customer::query()->findOrFail($customer), [
                'amount' => 1000, 'currency' => 'usd', 'category' => 'promotional', 'scope' => 'all',
            ]), $account)->id;
            $first = $this->draftInvoice($account, $customer, 800);
            $second = $this->draftInvoice($account, $customer, 800);
            $grants[$round] = [$grants[$round], [$first, $second]];

            return [...$this->http($account, "/v1/invoices/{$first}/finalize"), ...$this->http($account, "/v1/invoices/{$second}/finalize"), ...$this->http($account, "/v1/invoices/{$second}/finalize")];
        });

        foreach ($results as $round => $outcomes) {
            [$grant, $invoices] = $grants[$round];
            $ledger = CreditBalanceTransaction::query()->where('credit_grant_id', $grant)->get();
            $applied = $ledger->where('kind', 'applied')->sum('amount');
            $balance = $ledger->where('type', 'credit')->sum('amount') - $ledger->where('type', 'debit')->sum('amount');
            $due = Invoice::query()->whereIn('id', $invoices)->sum('amount_due');

            $this->assertSame(200, $outcomes[0]['status']);
            $this->assertContains(200, [$outcomes[1]['status'], $outcomes[2]['status']], "round {$round}: the second invoice finalizes once");
            $this->assertSame(1000, (int) $applied, "round {$round}: the whole grant is spent, once");
            $this->assertSame(0, (int) $balance, "round {$round}: balance is zero, never negative");
            $this->assertSame(1600 - 1000, (int) $due, "round {$round}: invoices owe what the credits did not cover");
        }
    }

    public function test_credits_are_not_double_spent_between_a_renewal_and_a_manual_invoice(): void
    {
        $account = $this->billingAccount();
        $rounds = [];

        $results = $this->race(3, 3, function (int $round) use ($account, &$rounds): array {
            $customer = $this->inMode(false, fn () => $this->makeCustomer(['email' => "mix{$round}.{$this->run}@example.com"]), $account);
            $subscription = $this->inMode(false, fn () => $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 800])), $account);
            $grant = $this->inMode(false, fn () => app(CreditGrantService::class)->create($customer, [
                'amount' => 1000, 'currency' => 'usd', 'category' => 'promotional', 'scope' => 'all',
            ]), $account);
            $manual = $this->draftInvoice($account, $customer->id, 800);
            $due = now()->subMinute()->startOfSecond();
            Subscription::query()->whereKey($subscription->id)->update([
                'billing_cycle_anchor' => $due->copy()->subMonth(), 'current_period_start' => $due->copy()->subMonth(), 'current_period_end' => $due,
            ]);
            $rounds[$round] = [$grant->id, $subscription->id, $manual];

            return [['op' => 'advance'], ...$this->http($account, "/v1/invoices/{$manual}/finalize"), ['op' => 'advance']];
        });

        foreach ($results as $round => $outcomes) {
            [$grant, $subscription, $manual] = $rounds[$round];
            $ledger = CreditBalanceTransaction::query()->where('credit_grant_id', $grant)->get();
            $balance = $ledger->where('type', 'credit')->sum('amount') - $ledger->where('type', 'debit')->sum('amount');

            $this->assertSame([], collect($outcomes)->where('ok', false)->all());
            $this->assertSame(200, $outcomes[1]['status']);
            $due = Invoice::query()->whereIn('id', [$manual, ...Invoice::query()->where('subscription_id', $subscription)->where('billing_reason', 'subscription_cycle')->pluck('id')])->sum('amount_due');

            $this->assertSame(1000, (int) $ledger->where('kind', 'applied')->sum('amount'), "round {$round}: the grant is spent once, not twice");
            $this->assertSame(0, (int) $balance, "round {$round}: balance never negative");
            $this->assertSame(1600 - 1000, (int) $due, "round {$round}: the renewal and the manual invoice owe what the credits did not cover");
        }
    }

    /** Staggers the operations by $ms after the release, so rounds cover each interleaving instead of always the same winner. */
    private function after(int $ms, array ...$operations): array
    {
        return array_map(fn (array $operation) => $operation + ['delay' => $ms], array_merge(...$operations));
    }

    /** One side waits the stagger, which one alternates by round. */
    private function stagger(int $round, array $first, array $second): array
    {
        $ms = [0, 10, 25, 50, 100, 200][intdiv($round, 2) % 6];

        return $round % 2 === 0 ? [...$first, ...$this->after($ms, $second)] : [...$this->after($ms, $first), ...$second];
    }

    public function test_voiding_and_finalizing_the_same_draft_leave_one_consistent_outcome(): void
    {
        $account = $this->createAccount("Void {$this->run}");
        $customer = $this->newCustomer($account);
        $drafts = [];

        $results = $this->race(4, 12, function (int $round) use ($account, $customer, &$drafts): array {
            $drafts[$round] = $id = $this->draftInvoice($account, $customer, 900);

            return $this->stagger($round, [...$this->http($account, "/v1/invoices/{$id}/finalize", times: 2)], [...$this->http($account, "/v1/invoices/{$id}/void", times: 2)]);
        });

        foreach ($results as $round => $outcomes) {
            $id = $drafts[$round];
            $invoice = Invoice::withoutGlobalScopes()->find($id);

            $this->assertNotContains(500, collect($outcomes)->pluck('status')->all(), "round {$round}: no crash");
            $this->assertSame(1, $this->eventCount('invoice.finalized', $id), "round {$round}: finalized once");
            $this->assertNotNull($invoice->number);
            $this->assertNotNull($invoice->finalized_at);

            if ($invoice->status->value === 'void') {
                $this->assertSame(1, $this->eventCount('invoice.voided', $id), "round {$round}: voided after finalize, announced once");
                $this->assertSame(0, $invoice->amount_remaining);
            } else {
                $this->assertSame(['open', 0], [$invoice->status->value, $this->eventCount('invoice.voided', $id)], "round {$round}: the void hit the draft and was refused");
            }
        }

        $this->assertSame(12, Invoice::withoutGlobalScopes()->where('account_id', $account->id)->whereNotNull('number')->count());
        $this->assertSame(12, (int) DB::table('sequences')->where('account_id', $account->id)->where('name', 'invoice')->value('value'), 'one number per finalization, none burnt by a refused void');
    }

    public function test_the_dunning_step_never_escalates_an_invoice_a_payment_report_just_paid(): void
    {
        $account = $this->billingAccount();
        $subscriptions = [];

        $results = $this->race(4, 12, function (int $round) use ($account, &$subscriptions): array {
            $customer = $this->inMode(false, fn () => $this->makeCustomer(['email' => "dun{$round}.{$this->run}@example.com"]), $account);
            $subscription = $this->inMode(false, fn () => $this->makeSubscription($customer), $account);
            $invoice = $subscription->latest_invoice_id;
            Subscription::query()->whereKey($subscription->id)->update(['collection_method' => 'charge_automatically']);
            Invoice::query()->whereKey($invoice)->update(['collection_method' => 'charge_automatically', 'due_date' => null, 'grace_ends_at' => now()->subMinute()]);
            $subscriptions[$round] = [$subscription->id, $invoice];

            return $this->stagger($round, $this->http($account, "/v1/invoices/{$invoice}/pay", ['payment_reference' => "gw_dun_{$round}"], times: 2), [['op' => 'dun', 'account' => $account->id, 'id' => $invoice], ['op' => 'dun', 'account' => $account->id, 'id' => $invoice]]);
        });

        foreach ($results as $round => $outcomes) {
            [$id, $invoiceId] = $subscriptions[$round];
            $invoice = Invoice::query()->findOrFail($invoiceId);
            $overdue = Event::query()->where('type', 'invoice.overdue')->where('object_id', $invoiceId)->get();
            $requested = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoiceId)->get();

            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: nothing crashed");
            $this->assertSame('paid', $invoice->status->value);
            $this->assertSame('active', Subscription::query()->findOrFail($id)->status->value, "round {$round}: the subscription ends active");
            $this->assertNull($invoice->dunning_ended_at);
            $this->assertSame(1, $this->eventCount('invoice.paid', $invoiceId));
            // An event snapshots the invoice as it was: an escalation or request after payment would show it paid.
            $this->assertSame([], $overdue->filter(fn ($e) => $e->data['status'] !== 'open')->all(), "round {$round}: no overdue after paid");
            $this->assertSame([], $requested->filter(fn ($e) => $e->data['status'] !== 'open')->all(), "round {$round}: no request after paid");
            $this->assertLessThanOrEqual(1, $overdue->count());
        }
    }

    public function test_voiding_or_expiring_a_grant_while_an_invoice_consumes_it_never_overspends(): void
    {
        $account = $this->billingAccount();
        $grants = [];

        $results = $this->race(5, 12, function (int $round) use ($account, &$grants): array {
            $customer = $this->newCustomer($account, "wipe{$round}.{$this->run}@example.com");
            $grant = $this->inMode(false, fn () => app(CreditGrantService::class)->create(Customer::query()->findOrFail($customer), [
                'amount' => 1000, 'currency' => 'usd', 'category' => 'promotional', 'scope' => 'all',
            ]), $account)->id;
            $invoice = $this->draftInvoice($account, $customer, 800);
            $grants[$round] = [$grant, $invoice];
            $end = intdiv($round, 2) % 2 === 0 ? 'void' : 'expire';

            return $this->stagger($round, $this->http($account, "/v1/invoices/{$invoice}/finalize", times: 2), [...$this->http($account, "/v1/billing/credit_grants/{$grant}/{$end}"), ['op' => 'advance'], ...$this->http($account, "/v1/billing/credit_grants/{$grant}/{$end}")]);
        });

        foreach ($results as $round => $outcomes) {
            [$grant, $invoice] = $grants[$round];
            $ledger = CreditBalanceTransaction::query()->where('credit_grant_id', $grant)->get();
            $applied = (int) $ledger->where('kind', 'applied')->sum('amount');
            $writtenOff = (int) $ledger->whereIn('kind', ['voided', 'expired'])->sum('amount');

            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: nothing crashed");
            $this->assertContains($applied, [0, 800], "round {$round}: the invoice took all it needed or nothing");
            $this->assertSame(1000, $applied + $writtenOff, "round {$round}: applied plus written off is exactly what the grant held");
            $this->assertLessThanOrEqual(1, $ledger->whereIn('kind', ['voided', 'expired'])->count(), "round {$round}: written off once");
            $this->assertSame(0, (int) ($ledger->where('type', 'credit')->sum('amount') - $ledger->where('type', 'debit')->sum('amount')), "round {$round}: balance is zero, never negative");
            $this->assertSame(800 - $applied, Invoice::query()->findOrFail($invoice)->amount_due, "round {$round}: the invoice owes what the grant did not cover");
        }
    }

    public function test_pausing_or_resuming_while_the_engine_renews_never_bills_a_paused_period(): void
    {
        $account = $this->billingAccount();
        $subscriptions = [];

        $results = $this->race(5, 12, function (int $round) use ($account, &$subscriptions): array {
            $customer = $this->inMode(false, fn () => $this->makeCustomer(['email' => "pause{$round}.{$this->run}@example.com"]), $account);
            $subscription = $this->inMode(false, fn () => $this->makeSubscription($customer), $account);
            $paused = intdiv($round, 2) % 2 === 1;
            $due = now()->subMinute()->startOfSecond();

            $paused && $this->inMode(false, fn () => app(SubscriptionService::class)->pause($subscription, ['proration_behavior' => 'none']), $account);
            Subscription::query()->whereKey($subscription->id)->update([
                'billing_cycle_anchor' => $due->copy()->subMonth(), 'current_period_start' => $due->copy()->subMonth(), 'current_period_end' => $due,
            ]);
            $subscriptions[$round] = [$subscription->id, $due, $paused];
            $change = $this->http($account, "/v1/subscriptions/{$subscription->id}/".($paused ? 'resume' : 'pause'), $paused ? [] : ['proration_behavior' => 'none']);

            return $this->stagger($round, $change, [['op' => 'renew', 'account' => $account->id, 'id' => $subscription->id], ['op' => 'renew', 'account' => $account->id, 'id' => $subscription->id], ['op' => 'renew', 'account' => $account->id, 'id' => $subscription->id], ['op' => 'renew', 'account' => $account->id, 'id' => $subscription->id]]);
        });

        foreach ($results as $round => $outcomes) {
            [$id, $due, $wasPaused] = $subscriptions[$round];
            $subscription = Subscription::query()->findOrFail($id);
            $renewals = Invoice::query()->where('subscription_id', $id)->where('billing_reason', 'subscription_cycle')->count();
            $advanced = $subscription->current_period_start->getTimestamp() === $due->getTimestamp();

            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: nothing crashed");
            $this->assertSame([200], collect($outcomes)->pluck('status')->filter()->unique()->all());

            if ($wasPaused) {
                $this->assertSame(0, $renewals, "round {$round}: a period that was paused is never renewed");
                $this->assertSame(['active', false], [$subscription->status->value, $advanced]);
                $this->assertSame(1, $this->eventCount('customer.subscription.resumed', $id));
            } else {
                $this->assertSame($advanced ? 1 : 0, $renewals, "round {$round}: one renewal exactly when the period advanced once");
                $this->assertSame('paused', $subscription->status->value);
            }
        }
    }

    public function test_credit_notes_naming_one_refund_at_once_never_claim_more_than_it_returned(): void
    {
        $account = $this->billingAccount();
        $customer = $this->newCustomer($account);
        $invoices = [];

        $results = $this->race(4, 3, function (int $round) use ($account, $customer, &$invoices): array {
            $invoices[$round] = $id = $this->openInvoice($account, $customer, 1000);
            $refund = $this->inMode(false, function () use ($id, $round): string {
                $invoice = Invoice::query()->findOrFail($id);
                $payment = Payment::create([
                    'invoice_id' => $id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => "cn_race_{$round}_{$this->run}",
                    'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
                ]);
                app(InvoiceService::class)->markPaid($invoice, $payment);

                return app(RefundRecorder::class)->record($payment, ['reference' => "re_race_{$round}_{$this->run}", 'amount' => 600])->id;
            }, $account);

            return $this->http($account, '/v1/credit_notes', ['invoice' => $id, 'amount' => 400, 'refunds' => [['refund' => $refund, 'amount_refunded' => 400]]], times: 4);
        });

        foreach ($results as $round => $outcomes) {
            $statuses = collect($outcomes)->pluck('status');
            $codes = collect($outcomes)->where('status', 400)->pluck('body.error.code')->unique()->values()->all();

            $this->assertSame(1, $statuses->filter(fn ($status) => $status === 200)->count(), "round {$round}: one note fits the 600 refunded");
            $this->assertSame(['credit_note_refund_exceeds_refund'], $codes, "round {$round}: the others are refused, not crashed");
            $this->assertSame(1, CreditNote::withoutGlobalScopes()->where('invoice_id', $invoices[$round])->where('status', 'issued')->count());
        }
    }

    public function test_a_payment_link_never_completes_more_sessions_than_its_limit(): void
    {
        $account = $this->billingAccount();
        config(['billing.payments.default' => 'fake']);
        $links = [];

        $results = $this->race(5, 4, function (int $round) use ($account, &$links): array {
            $price = $this->inMode(false, fn () => $this->makePrice(), $account);
            $link = $this->inMode(false, fn () => app(PaymentLinkService::class)->create([
                'line_items' => [['price' => $price->id]], 'restrictions' => ['completed_sessions' => ['limit' => 2]],
            ]), $account);
            $links[$round] = $link->id;

            return array_map(fn (int $n) => [
                'op' => 'complete', 'account' => $account->id, 'email' => "buyer{$n}.{$round}.{$this->run}@example.com",
                'session' => $this->inMode(false, fn () => app(PaymentLinkService::class)->checkoutSession($link), $account)->id,
            ], range(1, 5));
        });

        foreach ($results as $round => $outcomes) {
            $link = PaymentLink::query()->findOrFail($links[$round]);
            $done = collect($outcomes)->where('completed', true);
            $refused = collect($outcomes)->where('completed', false);

            $this->assertSame([], collect($outcomes)->where('ok', false)->all(), "round {$round}: nothing crashed");
            $this->assertCount(2, $done, "round {$round}: exactly the limit completes");
            $this->assertSame([410], $refused->pluck('status')->unique()->values()->all());
            $this->assertSame([2, 2], [$link->completed_sessions_count, CheckoutSession::query()->where('payment_link_id', $link->id)->where('status', 'complete')->count()]);
            $this->assertSame(2, Subscription::query()->whereIn('customer_id', Customer::query()->where('email', 'like', "buyer%.{$round}.{$this->run}@example.com")->pluck('id'))->count());
        }
    }
}
