<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->json('shipping_allowed_countries')->nullable();
            $table->string('consent_terms_of_service', 10)->nullable();
        });

        Schema::table('payment_link_items', fn (Blueprint $table) => $table->json('tax_rates')->nullable());

        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->json('shipping_allowed_countries')->nullable();
            $table->json('shipping_details')->nullable();
            $table->string('consent_terms_of_service', 10)->nullable();
            $table->json('consent')->nullable();
        });

        Schema::table('pricing_tables', fn (Blueprint $table) => $table->json('appearance')->nullable());
    }

    public function down(): void
    {
        Schema::table('pricing_tables', fn (Blueprint $table) => $table->dropColumn('appearance'));
        Schema::table('checkout_sessions', fn (Blueprint $table) => $table->dropColumn(['shipping_allowed_countries', 'shipping_details', 'consent_terms_of_service', 'consent']));
        Schema::table('payment_link_items', fn (Blueprint $table) => $table->dropColumn('tax_rates'));
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn(['shipping_allowed_countries', 'consent_terms_of_service']));
    }
};
