<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            // {<currency>: {unit_amount, unit_amount_decimal, tiers, tax_behavior}} next to the price's default currency.
            $table->json('currency_options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn('currency_options');
        });
    }
};
