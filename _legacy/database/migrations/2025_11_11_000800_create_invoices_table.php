<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('invoices', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_id');
            $table->uuid('invoice_code')->unique();
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('amount_due_cents')->default(0);
            $table->unsignedBigInteger('amount_paid_cents')->default(0);
            $table->unsignedBigInteger('subtotal_cents')->default(0);
            $table->unsignedBigInteger('discount_total_cents')->default(0);
            $table->char('currency_code', 3);
            $table->timestampTz('billing_period_start');
            $table->timestampTz('billing_period_end');
            $table->timestampTz('due_at');
            $table->timestampTz('paid_at')->nullable();
            $table->string('external_payment_reference')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
            $table->foreign('currency_code')->references('code')->on('currencies');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};

