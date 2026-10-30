<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('number')->nullable(); // assigned on finalize
            $table->string('customer_id', 40);
            $table->string('subscription_id', 40)->nullable();
            $table->string('status'); // draft | open | paid | void | uncollectible
            $table->string('billing_reason');
            $table->string('collection_method');
            $table->char('currency', 3);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->string('discount_id', 40)->nullable();
            $table->unsignedBigInteger('total_discount_amount')->default(0);
            $table->bigInteger('total')->default(0);
            $table->bigInteger('starting_balance')->default(0);
            $table->bigInteger('ending_balance')->nullable();
            $table->unsignedBigInteger('amount_due')->default(0);
            $table->unsignedBigInteger('amount_paid')->default(0);
            $table->unsignedBigInteger('amount_remaining')->default(0);
            $table->timestamp('due_date')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('next_payment_attempt')->nullable();
            $table->boolean('paid_out_of_band')->default(false);
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamp('marked_uncollectible_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('subscription_id')->references('id')->on('subscriptions');
            $table->index(['status', 'due_date']);
            $table->unique(['account_id', 'livemode', 'number']);
            $table->index(['status', 'next_payment_attempt']);
        });

        Schema::create('invoice_line_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('invoice_id', 40);
            $table->string('subscription_item_id', 40)->nullable();
            $table->string('price_id', 40)->nullable();
            $table->string('description');
            $table->unsignedBigInteger('quantity')->default(1);
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->boolean('proration')->default(false);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('invoice_id')->references('id')->on('invoices')->cascadeOnDelete();
        });

        // Pending charges/credits (e.g. prorations) that get swept into the customer's next invoice.
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('customer_id', 40);
            $table->string('subscription_id', 40)->nullable();
            $table->string('invoice_id', 40)->nullable();
            $table->string('price_id', 40)->nullable();
            $table->string('description');
            $table->unsignedBigInteger('quantity')->default(1);
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->boolean('proration')->default(false);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('subscription_id')->references('id')->on('subscriptions');
            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
        });

        Schema::create('sequences', function (Blueprint $table) {
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('name');
            $table->unsignedBigInteger('value')->default(0);

            $table->primary(['account_id', 'livemode', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoice_line_items');
        Schema::dropIfExists('invoices');
    }
};
