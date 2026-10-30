<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone', 20)->nullable();
            $table->text('description')->nullable();
            $table->string('individual_name', 150)->nullable();
            $table->string('business_name', 150)->nullable();
            $table->json('address')->nullable();
            $table->json('shipping')->nullable();
            $table->json('preferred_locales')->nullable();
            $table->string('tax_exempt', 10)->default('none');
            $table->string('invoice_prefix', 12)->nullable();
            $table->unsignedInteger('next_invoice_sequence')->default(1);
            $table->json('invoice_settings')->nullable();
            $table->boolean('delinquent')->default(false);
            $table->softDeletes();

            $table->unique(['account_id', 'livemode', 'invoice_prefix']);
        });

        Schema::create('customer_balance_transactions', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('customer_id', 40);
            $table->string('type', 40);
            $table->bigInteger('amount');
            $table->bigInteger('ending_balance');
            $table->char('currency', 3);
            $table->string('description', 350)->nullable();
            $table->string('invoice_id', 40)->nullable();
            $table->string('credit_note_id', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['customer_id', 'id']);
            $table->foreign('customer_id')->references('id')->on('customers');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_balance_transactions');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'livemode', 'invoice_prefix']);
            $table->dropSoftDeletes();
            $table->dropColumn([
                'phone', 'description', 'individual_name', 'business_name', 'address', 'shipping', 'preferred_locales',
                'tax_exempt', 'invoice_prefix', 'next_invoice_sequence', 'invoice_settings', 'delinquent',
            ]);
        });
    }
};
