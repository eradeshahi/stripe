<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // A renewal held as a draft while its subscription was unpaid; released when it recovers.
            $table->timestamp('held_at')->nullable();
        });

        DB::table('invoices')->where('status', 'draft')->where('auto_advance', false)->where('billing_reason', 'subscription_cycle')
            ->whereIn('subscription_id', DB::table('subscriptions')->where('status', 'unpaid')->select('id'))
            ->update(['held_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('held_at');
        });
    }
};
