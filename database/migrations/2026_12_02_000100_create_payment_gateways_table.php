<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A merchant's own connection to a payment gateway driver (config billing.payments.drivers).
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('driver', 40);
            $table->string('name', 100);
            $table->text('credentials'); // encrypted with APP_KEY
            $table->boolean('active')->default(true);
            $table->json('currencies')->nullable();
            $table->boolean('is_default')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'active']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('payment_gateway_id', 40)->nullable()->after('provider');
            // Single-purpose secret of /pay/return/{token}; never the pay_ id.
            $table->string('return_token', 64)->nullable()->unique();
            $table->text('return_url')->nullable();
            $table->json('redirect')->nullable();
            $table->index('payment_gateway_id');
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->string('payment_gateway_id', 40)->nullable()->after('provider');
            $table->index('payment_gateway_id');
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropIndex(['payment_gateway_id']);
            $table->dropColumn('payment_gateway_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['payment_gateway_id']);
            $table->dropUnique(['return_token']);
            $table->dropColumn(['payment_gateway_id', 'return_token', 'return_url', 'redirect']);
        });

        Schema::dropIfExists('payment_gateways');
    }
};
