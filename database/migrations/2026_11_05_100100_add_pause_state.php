<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('pause_resumes_at')->nullable();
            $table->string('pause_proration_behavior', 32)->nullable();
            $table->index(['status', 'pause_resumes_at']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            // Collection frozen by a pause; on resume the grace/dunning timeline is shifted by the frozen time.
            $table->timestamp('collection_paused_at')->nullable();
        });

        $paused = DB::table('subscriptions')->where(fn ($q) => $q->where('status', 'paused')->orWhereNotNull('pause_collection_behavior'))->select('id');

        DB::table('invoices')->where('status', 'open')->whereNull('dunning_ended_at')->whereIn('subscription_id', $paused)
            ->update(['collection_paused_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('collection_paused_at');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['status', 'pause_resumes_at']);
            $table->dropColumn(['paused_at', 'pause_resumes_at', 'pause_proration_behavior']);
        });
    }
};
