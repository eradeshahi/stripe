<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_links', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('public_token', 64)->unique();
            $table->boolean('active')->default(true);
            $table->boolean('allow_promotion_codes')->default(false);
            $table->json('after_completion');
            $table->string('customer_creation', 20)->default('if_required');
            $table->string('billing_address_collection', 20)->default('auto');
            $table->string('payment_method_collection', 20)->default('always');
            $table->json('subscription_data')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'active']);
        });

        Schema::create('payment_link_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('payment_link_id', 40)->index();
            $table->string('price_id', 40);
            $table->unsignedInteger('quantity')->nullable();
            $table->json('adjustable_quantity')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_link_items');
        Schema::dropIfExists('payment_links');
    }
};
