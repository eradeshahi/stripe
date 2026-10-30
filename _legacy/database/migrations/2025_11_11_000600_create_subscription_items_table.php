<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscription_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_id');
            $table->uuid('plan_feature_id')->nullable();
            $table->string('addon_code')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_amount_cents')->nullable();
            $table->enum('usage_type', ['licensed', 'metered'])->default('licensed');
            $table->timestampsTz();

            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
            $table->foreign('plan_feature_id')->references('id')->on('plan_features')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_items');
    }
};

