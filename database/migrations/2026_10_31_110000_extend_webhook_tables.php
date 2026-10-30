<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('api_version', 20)->nullable();
            $table->string('request_id', 40)->nullable();
            $table->string('idempotency_key')->nullable();
            $table->unsignedInteger('pending_webhooks')->default(0);
            $table->index(['account_id', 'livemode', 'created_at']);
        });

        Schema::table('webhook_endpoints', function (Blueprint $table) {
            // Encrypted payloads outgrow a 255-char column.
            $table->text('secret')->change();
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
            $table->text('description')->nullable();
            $table->string('disabled_reason', 20)->nullable(); // manual | failing
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('first_failure_at')->nullable();
        });

        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->string('trigger', 10)->default('auto'); // auto | manual
            $table->string('dedupe_key', 100)->nullable()->unique(); // event.endpoint, automatic deliveries only
            $table->string('error', 40)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->index(['status', 'next_attempt_at']);
            $table->index('webhook_endpoint_id');
        });

        Schema::create('webhook_delivery_attempts', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('webhook_delivery_id', 40);
            $table->unsignedInteger('attempt_number');
            $table->unsignedInteger('signature_t')->nullable();
            $table->string('request_url', 2048);
            $table->string('resolved_ip', 45)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error', 40)->nullable();
            $table->text('response_body')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->foreign('webhook_delivery_id')->references('id')->on('webhook_deliveries')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_delivery_attempts');
    }
};
