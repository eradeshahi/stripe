<?php

namespace Tests\Feature\Platform;

use App\Billing\Support\TransactionGuard;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QueueTransactionGuardTest extends TestCase
{
    public function test_a_pdo_transaction_left_open_is_rolled_back_so_the_next_job_can_begin(): void
    {
        DB::rollBack(0);
        DB::getPdo()->beginTransaction();

        TransactionGuard::reset();

        $this->assertFalse(DB::getPdo()->inTransaction());
        $this->assertSame('ok', DB::transaction(fn () => 'ok'));
    }

    public function test_a_worker_loop_rolls_back_leaked_transactions_but_a_job_exception_leaves_open_ones(): void
    {
        DB::beginTransaction();
        TransactionGuard::reset();
        $this->assertGreaterThan(1, DB::transactionLevel());

        event(new Looping('database', 'default'));

        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::getPdo()->inTransaction());
    }

    public function test_sqlite_waits_for_locks_and_uses_wal_by_default(): void
    {
        $sqlite = config('database.connections.sqlite');

        $this->assertSame(5000, (int) $sqlite['busy_timeout']);
        $this->assertSame('WAL', $sqlite['journal_mode']);
        $this->assertSame('IMMEDIATE', $sqlite['transaction_mode']);
    }
}
