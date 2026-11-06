<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->boolean('automatic_tax_enabled')->default(false);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('automatic_tax_enabled')->default(false);
            // complete | requires_location_inputs; null while automatic tax is off.
            $table->string('automatic_tax_status', 30)->nullable();
            $table->json('last_finalization_error')->nullable();
        });

        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->boolean('automatic_tax_enabled')->default(false);
            $table->string('automatic_tax_status', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->dropColumn(['automatic_tax_enabled', 'automatic_tax_status']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['automatic_tax_enabled', 'automatic_tax_status', 'last_finalization_error']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('automatic_tax_enabled');
        });
    }
};
