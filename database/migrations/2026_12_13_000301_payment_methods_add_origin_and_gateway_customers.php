<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            // checkout | setup | gateway | api
            $table->string('origin', 20)->nullable()->after('provider_reference');
        });

        // Methods saved with a payment were the only ones not created through the API.
        DB::table('payment_methods')->whereIn('id', DB::table('payments')->whereNotNull('payment_method_id')->select('payment_method_id'))->update(['origin' => 'checkout']);
        DB::table('payment_methods')->whereNull('origin')->update(['origin' => 'api']);

        // Which customer at a gateway connection (Stripe cus_..., PayPal customer id) is which of our customers.
        Schema::create('gateway_customers', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('payment_gateway_id', 40);
            $table->string('customer_id', 40);
            $table->string('reference', 191);
            $table->timestamps();

            $table->unique(['payment_gateway_id', 'reference']);
            $table->index(['account_id', 'livemode', 'payment_gateway_id', 'customer_id'], 'gateway_customers_customer_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_customers');

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('origin');
        });
    }
};
