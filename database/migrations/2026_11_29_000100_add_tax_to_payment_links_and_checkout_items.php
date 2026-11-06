<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->boolean('automatic_tax_enabled')->default(false);
        });

        Schema::table('checkout_session_items', function (Blueprint $table) {
            $table->json('tax_rates')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkout_session_items', fn (Blueprint $table) => $table->dropColumn('tax_rates'));
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn('automatic_tax_enabled'));
    }
};
