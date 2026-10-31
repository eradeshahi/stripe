<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_meters', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('display_name');
            $table->string('event_name', 100);
            $table->string('aggregation', 10); // sum | count | last
            $table->string('customer_key', 100)->default('stripe_customer_id');
            $table->string('value_key', 100)->default('value');
            $table->string('event_time_window', 10)->nullable(); // day | hour
            $table->string('status', 10)->default('active');
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'livemode', 'event_name']);
        });

        Schema::create('meter_events', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('billing_meter_id', 40);
            $table->string('customer_id', 40);
            $table->string('event_name', 100);
            $table->string('identifier', 100);
            $table->decimal('value', 24, 8)->default(0);
            $table->json('payload');
            $table->timestamp('timestamp');
            $table->timestamp('bucket_start')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->foreign('billing_meter_id')->references('id')->on('billing_meters');
            $table->foreign('customer_id')->references('id')->on('customers');
            $table->unique(['account_id', 'livemode', 'billing_meter_id', 'identifier'], 'meter_events_identifier_unique');
            $table->index(['billing_meter_id', 'customer_id', 'timestamp']);
        });

        Schema::create('meter_event_errors', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('billing_meter_id', 40)->nullable();
            $table->string('event_name', 100)->nullable();
            $table->string('identifier', 100)->nullable();
            $table->string('code', 60);
            $table->string('message', 500);
            $table->timestamps();

            $table->index(['account_id', 'livemode', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meter_event_errors');
        Schema::dropIfExists('meter_events');
        Schema::dropIfExists('billing_meters');
    }
};
