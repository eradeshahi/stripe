<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_settings', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->unsignedSmallInteger('renewal_grace_hours');
            $table->unsignedSmallInteger('payment_request_interval_hours');
            $table->json('dunning_retry_days');
            $table->unsignedSmallInteger('dunning_max_days');
            $table->string('final_action', 20);
            $table->boolean('mark_uncollectible')->default(false);
            $table->unsignedSmallInteger('incomplete_expiry_hours');
            $table->string('invoice_prefix', 12)->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'auto_advance')) {
                $table->boolean('auto_advance')->default(true);
            }

            $table->unsignedInteger('payment_request_count')->default(0);
            $table->timestamp('next_payment_request_at')->nullable();
            // End of the grace window (charge_automatically) or the due date (send_invoice); null = collection not started.
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('dunning_started_at')->nullable();
            $table->timestamp('dunning_ended_at')->nullable();

            $table->index(['status', 'dunning_ended_at', 'next_payment_request_at'], 'invoices_collection_index');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_collection_index');
            $table->dropColumn(['payment_request_count', 'next_payment_request_at', 'grace_ends_at', 'dunning_started_at', 'dunning_ended_at']);
        });

        Schema::dropIfExists('billing_settings');
    }
};
