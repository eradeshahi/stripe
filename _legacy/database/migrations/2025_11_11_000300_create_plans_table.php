<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('plans', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->enum('interval', ['daily', 'weekly', 'monthly', 'yearly', 'custom']);
            $table->unsignedInteger('interval_count')->default(1);
            $table->unsignedBigInteger('base_amount_cents');
            $table->char('currency_code', 3);
            $table->unsignedInteger('trial_period_days')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->foreign('currency_code')->references('code')->on('currencies');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};

