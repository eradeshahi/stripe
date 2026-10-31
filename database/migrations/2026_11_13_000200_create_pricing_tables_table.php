<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_tables', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('account_id', 40);
            $table->boolean('livemode')->default(false);
            $table->string('public_token', 64)->unique();
            $table->string('name', 200);
            $table->boolean('active')->default(true);
            $table->boolean('allow_promotion_codes')->default(false);
            // Columns: product, highlighted, features, button_text and the prices with their auto-created payment links.
            $table->json('columns');
            $table->json('allowed_origins')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'livemode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_tables');
    }
};
