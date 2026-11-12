<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // mode=setup sessions run at a gateway: its session id and URL, and the payment method they saved.
        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->string('payment_gateway_id', 40)->nullable();
            $table->string('provider_reference', 191)->nullable()->index();
            $table->text('gateway_url')->nullable();
            $table->string('payment_method_id', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->dropIndex(['provider_reference']);
            $table->dropColumn(['payment_gateway_id', 'provider_reference', 'gateway_url', 'payment_method_id']);
        });
    }
};
