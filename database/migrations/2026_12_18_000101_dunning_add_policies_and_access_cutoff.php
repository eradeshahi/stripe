<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dunning_policies', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode');
            $table->string('name', 100);
            $table->unsignedSmallInteger('renewal_grace_hours');
            $table->unsignedSmallInteger('payment_request_interval_hours');
            $table->json('dunning_retry_days');
            $table->unsignedSmallInteger('dunning_max_days');
            $table->string('final_action', 20);
            $table->boolean('mark_uncollectible');
            $table->unsignedSmallInteger('access_cutoff_days')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'livemode', 'created_at']);
        });

        Schema::table('billing_settings', fn (Blueprint $table) => $table->unsignedSmallInteger('access_cutoff_days')->nullable());
        Schema::table('customers', fn (Blueprint $table) => $table->string('dunning_policy', 40)->nullable());

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('dunning_policy', 40)->nullable();
            $table->timestamp('access_suspended_at')->nullable();
        });

        Schema::table('invoices', fn (Blueprint $table) => $table->timestamp('access_cutoff_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('access_cutoff_at'));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn(['dunning_policy', 'access_suspended_at']));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('dunning_policy'));
        Schema::table('billing_settings', fn (Blueprint $table) => $table->dropColumn('access_cutoff_days'));
        Schema::dropIfExists('dunning_policies');
    }
};
