<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscription_usage', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_item_id');
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->decimal('quantity', 12, 4);
            $table->unsignedBigInteger('unit_amount_cents')->default(0);
            $table->timestampTz('recorded_at');
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->foreign('subscription_item_id')->references('id')->on('subscription_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_usage');
    }
};

