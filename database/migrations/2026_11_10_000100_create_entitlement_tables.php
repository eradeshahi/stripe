<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('features', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('name', 80);
            $table->string('lookup_key', 80);
            $table->boolean('active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode', 'lookup_key']);
        });

        Schema::create('product_features', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('product_id', 40);
            $table->string('feature_id', 40);
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('feature_id')->references('id')->on('features');
            $table->unique(['product_id', 'feature_id']);
            $table->index('feature_id');
        });

        // The last computed set per customer: gives entitlements stable ids and lets the engine tell when the set changed.
        Schema::create('active_entitlements', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('feature_id', 40);
            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('feature_id')->references('id')->on('features');
            $table->unique(['customer_id', 'feature_id']);
            $table->index('feature_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('active_entitlements');
        Schema::dropIfExists('product_features');
        Schema::dropIfExists('features');
    }
};
