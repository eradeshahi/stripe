<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per collection attempt against a payment provider (external gateway today, in-house later).
        Schema::create('payments', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('invoice_id', 40);
            $table->string('customer_id', 40);
            $table->string('provider');
            $table->string('provider_reference')->nullable();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status'); // pending | requires_action | succeeded | failed | canceled
            $table->text('redirect_url')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('invoice_id')->references('id')->on('invoices');
            $table->foreign('customer_id')->references('id')->on('customers');
            $table->unique(['provider', 'provider_reference']);
        });

        Schema::create('events', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('type')->index();
            $table->string('object_id', 40)->index();
            $table->json('data');
            $table->json('previous_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('url');
            $table->string('secret');
            $table->json('enabled_events');
            $table->string('status')->default('enabled');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('webhook_endpoint_id', 40);
            $table->string('event_id', 40);
            $table->string('status')->default('pending'); // pending | succeeded | failed
            $table->unsignedInteger('attempts')->default(0);
            $table->integer('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('webhook_endpoint_id')->references('id')->on('webhook_endpoints')->cascadeOnDelete();
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('key');
            $table->string('request_hash', 64);
            $table->string('method', 10);
            $table->string('path');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode', 'key']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('events');
        Schema::dropIfExists('payments');
    }
};
