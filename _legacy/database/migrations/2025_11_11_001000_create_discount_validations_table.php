<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('discount_validations', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_id');
            $table->string('discount_code');
            $table->json('response_payload')->nullable();
            $table->boolean('is_valid')->default(false);
            $table->unsignedBigInteger('discount_amount_cents')->nullable();
            $table->decimal('discount_percentage', 5, 2)->nullable();
            $table->timestampTz('validated_at');
            $table->timestampsTz();

            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_validations');
    }
};

