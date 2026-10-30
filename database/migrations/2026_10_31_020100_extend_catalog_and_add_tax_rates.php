<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('images')->nullable();
            $table->json('marketing_features')->nullable();
            $table->string('statement_descriptor', 22)->nullable();
            $table->string('unit_label', 12)->nullable();
            $table->string('url', 2048)->nullable();
            $table->string('default_price_id', 40)->nullable();
        });

        Schema::table('prices', function (Blueprint $table) {
            $table->bigInteger('unit_amount')->nullable()->change();
        });

        Schema::table('prices', function (Blueprint $table) {
            $table->string('billing_scheme', 20)->default('per_unit');
            // Decimal amounts are strings: floats cannot hold 0.05-style sub-cent prices exactly.
            $table->string('unit_amount_decimal', 40)->nullable();
            $table->string('tiers_mode', 20)->nullable();
            $table->json('tiers')->nullable();
            $table->json('transform_quantity')->nullable();
            $table->string('nickname')->nullable();
            $table->string('tax_behavior', 20)->default('unspecified');
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->index(['account_id', 'livemode']);
            $table->string('display_name', 50);
            $table->string('description')->nullable();
            $table->string('jurisdiction', 50)->nullable();
            $table->decimal('percentage', 8, 4);
            $table->boolean('inclusive');
            $table->boolean('active')->default(true);
            $table->char('country', 2)->nullable();
            $table->string('state', 10)->nullable();
            $table->string('tax_type', 30)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');

        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn(['billing_scheme', 'unit_amount_decimal', 'tiers_mode', 'tiers', 'transform_quantity', 'nickname', 'tax_behavior']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['images', 'marketing_features', 'statement_descriptor', 'unit_label', 'url', 'default_price_id']);
        });
    }
};
