<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_grants', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('name')->nullable();
            $table->string('category');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('scope')->default('metered');
            $table->unsignedSmallInteger('priority')->default(50);
            $table->timestamp('effective_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['customer_id', 'currency']);
            $table->index(['expires_at', 'closed_at']);
            $table->foreign('customer_id')->references('id')->on('customers');
        });

        Schema::create('credit_balance_transactions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('credit_grant_id', 40);
            $table->string('type'); // credit | debit
            $table->string('kind'); // granted, application_invoice_voided | applied, expired, voided
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('invoice_id', 40)->nullable();
            $table->string('invoice_line_item_id', 40)->nullable();
            $table->string('reverses_id', 40)->nullable();
            $table->timestamp('effective_at');
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['customer_id', 'created_at']);
            $table->index('credit_grant_id');
            $table->index('invoice_id');
            $table->foreign('credit_grant_id')->references('id')->on('credit_grants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_balance_transactions');
        Schema::dropIfExists('credit_grants');
    }
};
