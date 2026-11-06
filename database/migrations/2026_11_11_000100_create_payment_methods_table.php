<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40)->nullable();
            $table->string('type', 20);
            $table->string('provider', 40);
            $table->string('provider_reference', 191);
            $table->json('card')->nullable();
            $table->json('billing_details')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('detached_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['customer_id', 'id']);
            $table->unique(['account_id', 'livemode', 'provider', 'provider_reference'], 'payment_methods_token_unique');
            $table->foreign('customer_id')->references('id')->on('customers');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
