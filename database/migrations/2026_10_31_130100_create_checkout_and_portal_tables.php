<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_sessions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('mode', 20)->default('subscription');
            $table->string('status', 20)->default('open');
            $table->string('payment_status', 24)->default('unpaid');
            $table->string('ui_mode', 20)->default('hosted_page');
            // The hosted URL token is stored encrypted (so open sessions can show their url) and hashed (for lookup).
            $table->text('secret');
            $table->string('secret_hash', 64)->unique();
            $table->text('success_url');
            $table->text('cancel_url')->nullable();
            $table->string('client_reference', 200)->nullable();
            $table->string('customer_id', 40)->nullable()->index();
            $table->string('customer_email', 800)->nullable();
            $table->json('customer_details')->nullable();
            $table->string('subscription_id', 40)->nullable()->index();
            $table->string('invoice_id', 40)->nullable()->index();
            $table->char('currency', 3);
            $table->bigInteger('amount_subtotal')->default(0);
            $table->bigInteger('amount_total')->default(0);
            $table->bigInteger('amount_discount')->default(0);
            $table->bigInteger('amount_tax')->default(0);
            $table->json('discounts')->nullable();
            $table->boolean('allow_promotion_codes')->default(false);
            $table->string('payment_method_collection', 20)->default('always');
            $table->string('billing_address_collection', 20)->default('auto');
            $table->json('subscription_data')->nullable();
            $table->string('locale', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'status', 'expires_at'], 'checkout_sessions_sweep_index');
        });

        Schema::create('checkout_session_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('checkout_session_id', 40)->index();
            $table->string('price_id', 40);
            $table->string('description', 500);
            $table->unsignedInteger('quantity')->nullable();
            $table->json('adjustable_quantity')->nullable();
            $table->bigInteger('unit_amount')->nullable();
            $table->bigInteger('amount_subtotal')->default(0);
            $table->bigInteger('amount_discount')->default(0);
            $table->bigInteger('amount_tax')->default(0);
            $table->bigInteger('amount_total')->default(0);
            $table->char('currency', 3);
            $table->boolean('recurring')->default(true);
            $table->timestamps();
        });

        Schema::create('billing_portal_configurations', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('name', 256)->nullable();
            $table->boolean('active')->default(true);
            // true for the default configuration, null otherwise, so the unique key allows exactly one default.
            $table->boolean('default_flag')->nullable();
            $table->text('default_return_url')->nullable();
            $table->json('business_profile')->nullable();
            $table->json('features');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode', 'default_flag'], 'billing_portal_configurations_default_unique');
        });

        Schema::create('billing_portal_sessions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40)->index();
            $table->string('configuration_id', 40);
            $table->text('return_url')->nullable();
            $table->string('locale', 20)->nullable();
            $table->json('flow')->nullable();
            $table->string('secret_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('opened_at')->nullable();
            $table->string('access_hash', 64)->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_portal_sessions');
        Schema::dropIfExists('billing_portal_configurations');
        Schema::dropIfExists('checkout_session_items');
        Schema::dropIfExists('checkout_sessions');
    }
};
