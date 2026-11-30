<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_corrections', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode');
            $table->string('invoice_id', 40);
            $table->string('invoice_line_item_id', 40);
            $table->string('customer_id', 40);
            $table->string('subscription_id', 40)->nullable();
            $table->string('billing_meter_id', 40);
            $table->string('price_id', 40)->nullable();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->bigInteger('quantity_before');
            $table->bigInteger('quantity_after');
            $table->bigInteger('amount');
            $table->string('currency', 3);
            $table->string('status', 20);
            $table->string('invoice_item_id', 40)->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'created_at']);
            $table->index('invoice_line_item_id');
        });

        Schema::table('billing_settings', function (Blueprint $table): void {
            $table->string('late_usage', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_corrections');
        Schema::table('billing_settings', fn (Blueprint $table) => $table->dropColumn('late_usage'));
    }
};
