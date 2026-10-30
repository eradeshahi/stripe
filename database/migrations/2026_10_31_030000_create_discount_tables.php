<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // `id` stays an internal key; the caller-facing coupon id lives in public_id so ids can repeat across accounts and modes.
        Schema::table('coupons', function (Blueprint $table) {
            $table->string('public_id', 40)->nullable();
            $table->json('applies_to_products')->nullable();
            $table->softDeletes();
            $table->unique(['account_id', 'livemode', 'public_id']);
        });

        Schema::create('promotion_codes', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('coupon_id', 40);
            $table->string('code', 500);
            $table->string('code_normalized', 500);
            $table->string('customer_id', 40)->nullable();
            $table->boolean('active_flag')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->boolean('first_time_transaction')->default(false);
            $table->unsignedBigInteger('minimum_amount')->nullable();
            $table->char('minimum_amount_currency', 3)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'code_normalized']);
            $table->index('coupon_id');
            $table->index('customer_id');
        });

        Schema::table('discounts', function (Blueprint $table) {
            $table->string('promotion_code_id', 40)->nullable()->index();
            $table->string('subscription_item_id', 40)->nullable()->index();
            $table->string('invoice_id', 40)->nullable()->index();
            $table->string('invoice_item_id', 40)->nullable()->index();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('discounts', function (Blueprint $table) {
            $table->dropColumn(['promotion_code_id', 'subscription_item_id', 'invoice_id', 'invoice_item_id', 'deleted_at']);
        });

        Schema::dropIfExists('promotion_codes');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'livemode', 'public_id']);
            $table->dropColumn(['public_id', 'applies_to_products', 'deleted_at']);
        });
    }
};
