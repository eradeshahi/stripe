<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->json('settings')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('api_keys', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('type'); // secret | restricted
            $table->string('name')->nullable();
            $table->string('prefix', 24); // e.g. sk_test_AbCd, safe to display
            $table->string('last4', 4);
            $table->string('hash', 64)->unique(); // sha256 of the full key
            $table->json('scopes')->nullable(); // restricted keys: {resource: read|write}
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
        });

        Schema::create('request_logs', function (Blueprint $table) {
            $table->string('id', 40)->primary(); // the req_ id returned in the Request-Id header
            $table->string('account_id', 40)->nullable();
            $table->boolean('livemode')->default(false);
            $table->string('api_key_prefix', 24)->nullable();
            $table->string('method', 10);
            $table->string('path');
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('duration_ms');
            $table->string('idempotency_key')->nullable();
            $table->string('error_type')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_logs');
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('accounts');
    }
};
