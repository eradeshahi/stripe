<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->index(['account_id', 'livemode', 'invoice_id']);
            $table->index(['account_id', 'livemode', 'customer_id']);
        });

        // Refunds only record money the merchant (or provider) already returned; nothing is moved from here.
        Schema::create('refunds', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('payment_id', 40);
            $table->string('invoice_id', 40);
            $table->string('customer_id', 40);
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status'); // pending | succeeded | failed | canceled
            $table->string('reference'); // the external refund id
            $table->string('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('payment_id')->references('id')->on('payments');
            $table->unique(['account_id', 'livemode', 'reference']);
            $table->index(['account_id', 'livemode', 'payment_id']);
        });

        // Not tenant-owned: a callback is stored before we know whose payment it touches.
        Schema::create('provider_callbacks', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            $table->string('callback_id');
            $table->string('account_id', 40)->nullable();
            $table->boolean('livemode')->default(false);
            $table->string('payment_id', 40)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'callback_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_callbacks');
        Schema::dropIfExists('refunds');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['account_id', 'livemode', 'invoice_id']);
            $table->dropIndex(['account_id', 'livemode', 'customer_id']);
            $table->dropColumn('refunded_amount');
        });
    }
};
