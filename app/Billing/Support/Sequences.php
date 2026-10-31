<?php

namespace App\Billing\Support;

use Illuminate\Support\Facades\DB;

/** Gap-free counters per account + mode (invoice numbers and the like). */
final class Sequences
{
    public static function next(string $name): int
    {
        $context = app(BillingContext::class);
        $key = ['account_id' => $context->account()->getKey(), 'livemode' => $context->livemode(), 'name' => $name];

        return DB::transaction(function () use ($key): int {
            // One atomic statement: a separate insert-then-increment can deadlock on MySQL when two
            // transactions create the same first counter row.
            DB::table('sequences')->upsert([$key + ['value' => 1]], array_keys($key), ['value' => DB::raw('sequences.value + 1')]);

            return (int) DB::table('sequences')->where($key)->value('value');
        });
    }
}
