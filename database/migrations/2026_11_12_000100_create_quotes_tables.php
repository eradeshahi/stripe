<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('status', 20)->default('draft');
            $table->string('number', 100)->nullable();
            $table->string('collection_method', 24)->default('charge_automatically');
            $table->unsignedInteger('days_until_due')->nullable();
            $table->char('currency', 3);
            $table->text('header')->nullable();
            $table->text('description')->nullable();
            $table->text('footer')->nullable();
            $table->json('discounts')->nullable();
            $table->json('subscription_data')->nullable();
            $table->json('computed')->nullable();
            $table->json('metadata')->nullable();
            $table->bigInteger('amount_subtotal')->default(0);
            $table->bigInteger('amount_total')->default(0);
            $table->bigInteger('amount_discount')->default(0);
            $table->bigInteger('amount_tax')->default(0);
            $table->string('subscription_id', 40)->nullable()->index();
            $table->string('invoice_id', 40)->nullable()->index();
            $table->string('from_quote_id', 40)->nullable()->index();
            $table->boolean('from_quote_is_revision')->default(false);
            // First quote of a revision chain (null on the first quote itself): the chain shares one number and one open quote.
            $table->string('root_quote_id', 40)->nullable()->index();
            $table->string('hosted_token', 100)->nullable()->unique();
            $table->dateTime('expires_at');
            $table->dateTime('finalized_at')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('canceled_at')->nullable();
            $table->dateTime('will_expire_notified_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'customer_id']);
            $table->index(['account_id', 'livemode', 'status', 'expires_at'], 'quotes_expiry_index');
            $table->unique(['account_id', 'livemode', 'number'], 'quotes_number_unique');
        });

        Schema::create('quote_line_items', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('quote_id', 40)->index();
            $table->string('price_id', 40);
            // Set when the line came from price_data: the price is a throwaway one, kept out of the catalog.
            $table->boolean('inline_price')->default(false);
            $table->text('description');
            $table->unsignedInteger('quantity')->nullable();
            $table->bigInteger('unit_amount')->nullable();
            $table->bigInteger('amount_subtotal')->default(0);
            $table->bigInteger('amount_discount')->default(0);
            $table->bigInteger('amount_tax')->default(0);
            $table->bigInteger('amount_total')->default(0);
            $table->char('currency', 3);
            $table->boolean('recurring')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_line_items');
        Schema::dropIfExists('quotes');
    }
};
