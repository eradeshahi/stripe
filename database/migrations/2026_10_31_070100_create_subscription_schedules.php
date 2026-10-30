<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_schedules', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('customer_id', 40);
            $table->string('subscription_id', 40)->nullable();
            $table->string('released_subscription_id', 40)->nullable();
            $table->string('status');
            $table->string('end_behavior')->default('release');
            $table->json('default_settings')->nullable();
            $table->timestamp('start_date');
            $table->unsignedSmallInteger('current_phase_position')->nullable();
            $table->boolean('manages_cancel_at')->default(false);
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->index(['status', 'start_date']);
        });

        Schema::create('subscription_schedule_phases', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('schedule_id', 40);
            $table->unsignedSmallInteger('position');
            $table->timestamp('start_date');
            $table->timestamp('end_date');
            $table->json('items');
            $table->json('add_invoice_items')->nullable();
            $table->json('discounts')->nullable();
            $table->string('billing_cycle_anchor')->nullable();
            $table->string('collection_method')->nullable();
            $table->string('default_payment_method')->nullable();
            $table->json('default_tax_rates')->nullable();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('days_until_due')->nullable();
            $table->json('metadata')->nullable();
            $table->string('proration_behavior')->default('create_prorations');
            $table->timestamp('trial_end')->nullable();
            $table->unsignedInteger('iterations')->nullable();
            $table->json('duration')->nullable();
            $table->timestamps();

            $table->foreign('schedule_id')->references('id')->on('subscription_schedules')->cascadeOnDelete();
            $table->unique(['schedule_id', 'position']);
        });

        if (! Schema::hasColumn('subscriptions', 'schedule_id')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->string('schedule_id', 40)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_schedule_phases');
        Schema::dropIfExists('subscription_schedules');
    }
};
