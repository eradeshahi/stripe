<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_schedules', function (Blueprint $table) {
            $table->string('currency', 3)->nullable()->after('end_behavior');
        });

        // A schedule bills in its subscription's currency; one not started yet billed its first price's default currency.
        DB::table('subscription_schedules')->orderBy('id')->each(function ($schedule) {
            $currency = $schedule->subscription_id ? DB::table('subscriptions')->where('id', $schedule->subscription_id)->value('currency') : null;

            if (! $currency) {
                $phase = DB::table('subscription_schedule_phases')->where('schedule_id', $schedule->id)->orderBy('position')->first();
                $price = $phase ? (json_decode($phase->items, true)[0]['price'] ?? null) : null;
                $currency = $price ? DB::table('prices')->where('id', $price)->value('currency') : null;
            }

            if ($currency) {
                DB::table('subscription_schedules')->where('id', $schedule->id)->update(['currency' => $currency]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscription_schedules', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
