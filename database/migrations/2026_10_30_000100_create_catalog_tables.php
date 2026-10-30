<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('external_id')->nullable()->index();
            $table->string('email')->nullable()->index();
            $table->string('name')->nullable();
            $table->char('currency', 3)->nullable();
            // Signed, in minor units. Negative = credit the customer can spend on future invoices.
            $table->bigInteger('balance')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        // Prices are immutable once created: to change a price, create a new one and archive the old.
        Schema::create('prices', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('product_id', 40);
            $table->string('lookup_key')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('unit_amount');
            $table->string('type'); // one_time | recurring
            $table->string('recurring_interval')->nullable(); // day | week | month | year
            $table->unsignedInteger('recurring_interval_count')->nullable();
            $table->string('usage_type')->nullable(); // licensed | metered
            $table->boolean('active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('products');
            $table->unique(['account_id', 'livemode', 'lookup_key']);
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('name')->nullable();
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->unsignedBigInteger('amount_off')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('duration'); // once | repeating | forever
            $table->unsignedInteger('duration_in_months')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->timestamp('redeem_by')->nullable();
            $table->boolean('valid')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('prices');
        Schema::dropIfExists('products');
        Schema::dropIfExists('customers');
    }
};
