<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('customer_email', 512)->nullable();
            $table->string('customer_name', 256)->nullable();
            $table->string('customer_phone', 20)->nullable();
            $table->json('customer_address')->nullable();
            $table->string('customer_tax_exempt', 10)->nullable();
            $table->text('description')->nullable();
            $table->text('footer')->nullable();
            $table->string('statement_descriptor', 22)->nullable();
            $table->json('custom_fields')->nullable();
            $table->boolean('auto_advance')->default(false);
            $table->timestamp('automatically_finalizes_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->unsignedInteger('days_until_due')->nullable();
            $table->json('default_tax_rates')->nullable();
            // null = inherit the subscription / customer discount, a list = exactly these discounts.
            $table->json('discount_ids')->nullable();
            $table->json('total_discount_amounts')->nullable();
            $table->json('total_taxes')->nullable();
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('subtotal_excluding_tax')->nullable();
            $table->bigInteger('total_excluding_tax')->nullable();
            $table->bigInteger('amount_overpaid')->default(0);
            $table->bigInteger('amount_paid_out_of_band')->default(0);
            $table->bigInteger('pre_payment_credit_notes_amount')->default(0);
            $table->bigInteger('post_payment_credit_notes_amount')->default(0);
            $table->boolean('attempted')->default(false);
            $table->string('last_payment_reference')->nullable();
            $table->json('last_payment_error')->nullable();
            $table->string('hosted_token', 64)->nullable()->unique();
            $table->timestamp('sent_at')->nullable();
        });

        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->string('invoice_item_id', 40)->nullable();
            $table->string('product_id', 40)->nullable();
            $table->boolean('discountable')->default(true);
            $table->json('discount_ids')->nullable();
            $table->json('discount_amounts')->nullable();
            $table->bigInteger('discount_amount')->default(0);
            $table->json('tax_rate_ids')->nullable();
            $table->json('taxes')->nullable();
            $table->bigInteger('tax_amount')->default(0);
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->boolean('discountable')->default(true);
            $table->json('discount_ids')->nullable();
            $table->json('tax_rate_ids')->nullable();
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('invoice_id', 40);
            $table->string('payment_id', 40)->nullable();
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('reference')->nullable();
            $table->boolean('out_of_band')->default(false);
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->unique(['invoice_id', 'reference']);
            $table->foreign('invoice_id')->references('id')->on('invoices');
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('invoice_id', 40);
            $table->string('customer_id', 40);
            $table->string('number')->nullable();
            $table->string('status', 10)->default('issued');
            $table->string('type', 20);
            $table->string('reason', 30)->nullable();
            $table->text('memo')->nullable();
            $table->char('currency', 3);
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('discount_amount')->default(0);
            $table->json('discount_amounts')->nullable();
            $table->json('total_taxes')->nullable();
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('total')->default(0);
            $table->bigInteger('pre_payment_amount')->default(0);
            $table->bigInteger('post_payment_amount')->default(0);
            $table->bigInteger('credit_amount')->default(0);
            $table->bigInteger('out_of_band_amount')->nullable();
            $table->json('refunds')->nullable();
            $table->string('customer_balance_transaction_id', 40)->nullable();
            $table->string('hosted_token', 64)->nullable()->unique();
            $table->timestamp('effective_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->index(['invoice_id', 'status']);
            $table->unique(['account_id', 'livemode', 'number']);
            $table->foreign('invoice_id')->references('id')->on('invoices');
            $table->foreign('customer_id')->references('id')->on('customers');
        });

        Schema::create('credit_note_lines', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('credit_note_id', 40);
            $table->string('invoice_line_item_id', 40)->nullable();
            $table->string('type', 20);
            $table->string('description')->nullable();
            $table->unsignedBigInteger('quantity')->nullable();
            $table->bigInteger('unit_amount')->nullable();
            $table->bigInteger('amount');
            $table->bigInteger('discount_amount')->default(0);
            $table->json('tax_rate_ids')->nullable();
            $table->json('taxes')->nullable();
            $table->bigInteger('tax_amount')->default(0);
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
            $table->foreign('credit_note_id')->references('id')->on('credit_notes')->cascadeOnDelete();
        });

        foreach (['customers', 'subscriptions'] as $name) {
            if (! Schema::hasColumn($name, 'default_tax_rates')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('default_tax_rates')->nullable());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_lines');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('invoice_payments');

        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn(['discountable', 'discount_ids', 'tax_rate_ids']));
        Schema::table('invoice_line_items', fn (Blueprint $table) => $table->dropColumn([
            'invoice_item_id', 'product_id', 'discountable', 'discount_ids', 'discount_amounts', 'discount_amount',
            'tax_rate_ids', 'taxes', 'tax_amount',
        ]));
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['hosted_token']);
            $table->dropColumn([
                'customer_email', 'customer_name', 'customer_phone', 'customer_address', 'customer_tax_exempt', 'description',
                'footer', 'statement_descriptor', 'custom_fields', 'auto_advance', 'automatically_finalizes_at', 'effective_at',
                'days_until_due', 'default_tax_rates', 'discount_ids', 'total_discount_amounts', 'total_taxes', 'tax',
                'subtotal_excluding_tax', 'total_excluding_tax', 'amount_overpaid', 'amount_paid_out_of_band',
                'pre_payment_credit_notes_amount', 'post_payment_credit_notes_amount', 'attempted', 'last_payment_reference',
                'last_payment_error', 'hosted_token', 'sent_at',
            ]);
        });
    }
};
