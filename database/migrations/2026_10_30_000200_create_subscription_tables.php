<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('customer_id', 40);
            $table->string('status');
            $table->string('collection_method'); // charge_automatically | send_invoice
            $table->unsignedInteger('days_until_due')->nullable();
            $table->char('currency', 3);
            $table->timestamp('billing_cycle_anchor');
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('trial_start')->nullable();
            $table->timestamp('trial_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('latest_invoice_id', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->index(['status', 'current_period_end']);
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('subscription_id', 40);
            $table->string('price_id', 40);
            $table->unsignedInteger('quantity')->nullable(); // null for metered prices
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
            $table->foreign('price_id')->references('id')->on('prices');
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('subscription_item_id', 40);
            $table->unsignedBigInteger('quantity');
            $table->string('action'); // increment | set
            $table->timestamp('timestamp');
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->foreign('subscription_item_id')->references('id')->on('subscription_items')->cascadeOnDelete();
            $table->index(['subscription_item_id', 'timestamp']);
            $table->unique(['account_id', 'livemode', 'idempotency_key']);
        });

        Schema::create('discounts', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('coupon_id', 40);
            $table->string('customer_id', 40);
            $table->string('subscription_id', 40)->nullable();
            $table->timestamp('start');
            $table->timestamp('end')->nullable();
            $table->timestamps();

            $table->foreign('coupon_id')->references('id')->on('coupons');
            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discounts');
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
    }
};
