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
            DB::table('sequences')->insertOrIgnore($key + ['value' => 0]);
            DB::table('sequences')->where($key)->increment('value');

            return (int) DB::table('sequences')->where($key)->value('value');
        });
    }
}
